<?php

declare(strict_types=1);

namespace MyInvoice\Service\Ai;

/**
 * Jediné místo pro prahy jistoty AI návrhů. Prahy jsou v RAW jednotkách, tedy v jistotě,
 * kterou vrátil model (0–1), resp. podíl hlasů sousedů u KNN.
 *
 * Dřív se škálovaná a raw hodnota míchaly: prompt chtěl „pod 0,3", eskalace porovnávala
 * škálovaných 0,12 (= raw 0,3) a ukládání zahazovalo škálovaných 0,2 (= raw 0,5). Teď se
 * všude porovnává raw a raw se i ukládá (`ai_raw_confidence`).
 *
 * Sloupec `confidence` dál nese škálovanou hodnotu se stropem {@see STORED_CAP}: drží
 * AI návrhy pod prahy automatického účtování (0,40 / 0,90) i pod filtrem „≥ 90 %"
 * hromadného schválení v Automatizaci. Databáze strop vynucuje (CHECK u `ai_suggestions`).
 */
final class AiConfidence
{
    /** Pod touto jistotou se automatický návrh neukládá a router eskaluje na silnější model. */
    public const MIN_RAW = 0.5;

    /** Od této jistoty je AI návrh „návrh", pod ní „ke kontrole". */
    public const SUGGEST_RAW = 0.95;

    /** Strop uložené (škálované) jistoty AI návrhu. */
    public const STORED_CAP = 0.40;

    public static function clamp(float $raw): float
    {
        return round(max(0.0, min(1.0, $raw)), 2);
    }

    /** Raw jistota → hodnota sloupce `confidence`. */
    public static function stored(float $raw): float
    {
        return round(self::STORED_CAP * self::clamp($raw), 2);
    }

    /** `suggest` (návrh) nebo `review` (ke kontrole). Neznámá jistota je vždy ke kontrole. */
    public static function band(?float $raw): string
    {
        return $raw !== null && $raw >= self::SUGGEST_RAW ? 'suggest' : 'review';
    }
}
