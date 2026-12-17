<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice;

/**
 * Ke které přijaté záloze patří samostatný přijatý daňový doklad k platbě (DDKP,
 * `document_kind = 'tax_document'` bez `parent_purchase_invoice_id`).
 *
 * Jediné místo pravidla: volá ho převod z POHODY (po vazbě z úhrady `RefDD` a z odkazu
 * v dokladu, {@see \MyInvoice\Service\Migration\Pohoda\DocumentLinker}), opravný nástroj
 * pro už převedené firmy ({@see \MyInvoice\Service\Migration\Pohoda\PohodaPurchaseTaxDocumentLinkRepair})
 * i návrh v detailu DDKP ({@see PurchaseTaxDocumentAdvanceLink::candidates()}).
 *
 * Klíče od nejsilnějšího; rozhoduje první, který najde aspoň jednu zálohu téhož dodavatele
 * a téže měny:
 *  1. číslo zálohy v textu DDKP („… k uhrazené zálohové faktuře č. X"), částka DDKP sedí
 *     na celou zálohu nebo na jednu její úhradu. POHODA text u přečíslovaných záloh nechává
 *     zastaralý, odkazuje pak na zálohu jiného dodavatele nebo jiné částky a klíč neplatí;
 *  2. stejné číslo dokladu dodavatele na DDKP i na záloze;
 *  3. úhrada zálohy ve výši DDKP, zaplacená nejvýš {@see PAYMENT_DAYS} dní od data plnění
 *     DDKP (DDKP vystavuje dodavatel k přijaté platbě, plnění = den platby). Záloha placená
 *     po částech tak dostane DDKP ke každé úhradě.
 *
 * Nikdy ne nejednoznačně: víc záloh pro jeden DDKP, víc DDKP k jedné úhradě nebo součet
 * DDKP nad částku zálohy nechá DDKP bez vazby a vrátí ho mezi nejednoznačnými. Záporný
 * (opravný) DDKP se váže jen stejným číslem dokladu dodavatele; text i částka u něj nejsou
 * jednoznačné (vratka i oprava DPH mohou patřit k libovolné dřívější záloze).
 */
final class PurchaseTaxDocumentAdvanceMatcher
{
    public const KEY_TEXT = 'advance_number_in_text';
    public const KEY_VENDOR_NUMBER = 'same_vendor_document_number';
    public const KEY_PAYMENT = 'vendor_amount_payment_date';

    /** Nejvýš tolik dní smí ležet úhrada zálohy od data plnění DDKP. */
    public const PAYMENT_DAYS = 7;

    private const EPS = 0.005;

    /** Popis klíče pro protokol a výpis nástroje. */
    public static function describe(string $key): string
    {
        return match ($key) {
            self::KEY_TEXT => 'číslo zálohy v textu DDKP',
            self::KEY_VENDOR_NUMBER => 'stejné číslo dokladu dodavatele',
            self::KEY_PAYMENT => 'dodavatel, částka a datum úhrady zálohy',
            default => $key,
        };
    }

    /**
     * @param list<array{id:int,vendor_id:int,currency_id:int,total:float,tax_date:?string,vendor_invoice_number:?string,text_advance:?string}> $taxDocuments
     *        samostatné DDKP k posouzení
     * @param list<array{id:int,vendor_id:int,currency_id:int,number:?string,vendor_invoice_number:?string,total:float,covered:float,payments:list<array{date:string,amount:float}>}> $advances
     *        nestornované zálohy dodavatelů těch DDKP; `covered` = součet DDKP už navázaných na zálohu
     * @return array{
     *   links: list<array{tax_document_id:int,advance_id:int,key:string}>,
     *   ambiguous: list<array{tax_document_id:int,key:string,advance_ids:list<int>,reason:string}>,
     *   negative: list<array{tax_document_id:int,hint_advance_ids:list<int>}>,
     *   unmatched: list<int>
     * }
     */
    public function match(array $taxDocuments, array $advances): array
    {
        $byVendor = [];
        foreach ($advances as $a) {
            $byVendor[(int) $a['vendor_id']][] = $a;
        }
        $advanceById = array_column($advances, null, 'id');
        $out = ['links' => [], 'ambiguous' => [], 'negative' => [], 'unmatched' => []];
        $tentative = [];
        foreach ($taxDocuments as $td) {
            $id = (int) $td['id'];
            $total = round((float) $td['total'], 2);
            $pool = array_values(array_filter($byVendor[(int) $td['vendor_id']] ?? [],
                static fn (array $a): bool => (int) $a['currency_id'] === (int) $td['currency_id'] && (int) $a['id'] !== $id));
            if (abs($total) < self::EPS) {
                $out['unmatched'][] = $id;
                continue;
            }
            if ($total < 0) {
                $byNumber = $this->byVendorNumber($td, $pool, $total);
                if (count($byNumber) === 1) {
                    $tentative[$id] = ['advance_id' => (int) $byNumber[0]['id'], 'key' => self::KEY_VENDOR_NUMBER, 'total' => $total, 'slot' => null];
                    continue;
                }
                $hints = array_map(static fn (array $a): int => (int) $a['id'], $byNumber !== [] ? $byNumber : $this->byText($td, $pool, null));
                $out['negative'][] = ['tax_document_id' => $id, 'hint_advance_ids' => $hints];
                continue;
            }
            $found = null;
            foreach ([self::KEY_TEXT, self::KEY_VENDOR_NUMBER, self::KEY_PAYMENT] as $key) {
                $candidates = match ($key) {
                    self::KEY_TEXT => $this->byText($td, $pool, $total),
                    self::KEY_VENDOR_NUMBER => $this->byVendorNumber($td, $pool, $total),
                    self::KEY_PAYMENT => $this->byPayment($td, $pool, $total),
                };
                if ($candidates !== []) {
                    $found = [$key, $candidates];
                    break;
                }
            }
            if ($found === null) {
                $out['unmatched'][] = $id;
                continue;
            }
            [$key, $candidates] = $found;
            $ids = array_values(array_unique(array_map(static fn (array $c): int => (int) $c['id'], $candidates)));
            if (count($candidates) !== 1) {
                $out['ambiguous'][] = ['tax_document_id' => $id, 'key' => $key, 'advance_ids' => $ids,
                    'reason' => 'odpovídá víc zálohám (' . self::describe($key) . ')'];
                continue;
            }
            $tentative[$id] = ['advance_id' => $ids[0], 'key' => $key, 'total' => $total, 'slot' => $candidates[0]['slot'] ?? null];
        }

        // Jednu úhradu zálohy dokládá jediný DDKP.
        $slots = [];
        foreach ($tentative as $id => $t) {
            if ($t['slot'] !== null) {
                $slots[$t['advance_id'] . '|' . $t['slot']][] = $id;
            }
        }
        foreach ($slots as $ids) {
            if (count($ids) > 1) {
                foreach ($ids as $id) {
                    $out['ambiguous'][] = ['tax_document_id' => $id, 'key' => $tentative[$id]['key'], 'advance_ids' => [$tentative[$id]['advance_id']],
                        'reason' => 'k téže úhradě zálohy patří víc DDKP'];
                    unset($tentative[$id]);
                }
            }
        }
        // DDKP zálohy dohromady nepřesáhnou její částku a nepůjdou pod nulu.
        $perAdvance = [];
        foreach ($tentative as $id => $t) {
            $perAdvance[$t['advance_id']][] = $id;
        }
        foreach ($perAdvance as $advanceId => $ids) {
            $a = $advanceById[$advanceId];
            $sum = round((float) $a['covered'] + array_sum(array_map(static fn (int $id): float => $tentative[$id]['total'], $ids)), 2);
            if ($sum - (float) $a['total'] > self::EPS * 2 || $sum < -self::EPS * 2) {
                foreach ($ids as $id) {
                    $out['ambiguous'][] = ['tax_document_id' => $id, 'key' => $tentative[$id]['key'], 'advance_ids' => [$advanceId],
                        'reason' => 'DDKP zálohy by dohromady překročily její částku'];
                    unset($tentative[$id]);
                }
            }
        }
        foreach ($tentative as $id => $t) {
            $out['links'][] = ['tax_document_id' => $id, 'advance_id' => $t['advance_id'], 'key' => $t['key']];
        }
        usort($out['links'], static fn (array $x, array $y): int => $x['tax_document_id'] <=> $y['tax_document_id']);
        usort($out['ambiguous'], static fn (array $x, array $y): int => $x['tax_document_id'] <=> $y['tax_document_id']);
        return $out;
    }

    /**
     * Zálohy s číslem z textu DDKP. `$total` null = bez kontroly částky (jen nápověda u záporného DDKP).
     *
     * @param array<string,mixed> $td
     * @param list<array<string,mixed>> $pool
     * @return list<array<string,mixed>>
     */
    private function byText(array $td, array $pool, ?float $total): array
    {
        $number = self::normalize($td['text_advance'] ?? null);
        if ($number === '') {
            return [];
        }
        $out = [];
        foreach ($pool as $a) {
            if (self::normalize($a['number'] ?? null) !== $number) {
                continue;
            }
            if ($total === null) {
                $out[] = $a;
                continue;
            }
            if (abs((float) $a['total'] - $total) < self::EPS * 2) {
                $out[] = $a;
                continue;
            }
            $slot = $this->paymentSlot($a, $total, null);
            if ($slot !== null) {
                $out[] = $a + ['slot' => $slot];
            }
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $td
     * @param list<array<string,mixed>> $pool
     * @return list<array<string,mixed>>
     */
    private function byVendorNumber(array $td, array $pool, float $total): array
    {
        $number = self::normalize($td['vendor_invoice_number'] ?? null);
        if (strlen($number) < 3) {
            return [];
        }
        return array_values(array_filter($pool, static fn (array $a): bool => self::normalize($a['vendor_invoice_number'] ?? null) === $number
            && ($total > 0 ? $total <= (float) $a['total'] + self::EPS * 2 : true)));
    }

    /**
     * @param array<string,mixed> $td
     * @param list<array<string,mixed>> $pool
     * @return list<array<string,mixed>>
     */
    private function byPayment(array $td, array $pool, float $total): array
    {
        $date = $td['tax_date'] ?? null;
        if ($date === null || $date === '') {
            return [];
        }
        $out = [];
        foreach ($pool as $a) {
            $slot = $this->paymentSlot($a, $total, (string) $date);
            if ($slot !== null) {
                $out[] = $a + ['slot' => $slot];
            }
        }
        return $out;
    }

    /**
     * Index jediné úhrady zálohy ve výši `$total` (a do {@see PAYMENT_DAYS} dní od `$date`);
     * null = žádná nebo víc takových úhrad.
     *
     * @param array<string,mixed> $advance
     */
    private function paymentSlot(array $advance, float $total, ?string $date): ?int
    {
        $hits = [];
        foreach ($advance['payments'] ?? [] as $i => $p) {
            if (abs(abs((float) $p['amount']) - $total) >= self::EPS * 2) {
                continue;
            }
            if ($date !== null && abs(self::days((string) $p['date'], $date)) > self::PAYMENT_DAYS) {
                continue;
            }
            $hits[] = (int) $i;
        }
        return count($hits) === 1 ? $hits[0] : null;
    }

    private static function days(string $from, string $to): int
    {
        $a = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($from, 0, 10));
        $b = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($to, 0, 10));
        if ($a === false || $b === false) {
            return PHP_INT_MAX;
        }
        return (int) $a->diff($b)->format('%r%a');
    }

    private static function normalize(mixed $value): string
    {
        return strtoupper((string) preg_replace('/\s+/u', '', trim((string) ($value ?? ''))));
    }
}
