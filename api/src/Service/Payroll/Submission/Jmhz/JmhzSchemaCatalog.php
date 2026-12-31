<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Submission\Jmhz;

/**
 * Připnutý balíček XSD měsíčního hlášení. Na rozdíl od registračních vět
 * netvoří `jmhzPodani.xsd` dvojici se svou jedinou závislostí — táhne za sebou
 * `souhrn`, `PVPOJ`, `form` a přes něj všech osm formulářových schémat.
 * Ověřuje se proto CELÝ balík, ne jen vstupní bod: `schemaValidate()` neumí
 * vypnout síť a jediné, co drží běh offline, je fakt, že každý
 * `schemaLocation` míří na relativní soubor uvnitř balíčku s ověřeným otiskem.
 * Kdyby se kterýkoli z nich dal vyměnit, dala by se validace obejít.
 */
final class JmhzSchemaCatalog
{
    public const PACKAGE_KEY = 'jmhz-1.4.3.6';
    public const ENTRY_POINT = 'jmhzPodani.xsd';

    /**
     * Verze datové věty (atribut `jmhz/@verze`) se drží tvaru `XX.YY.ZZ` podle
     * `xs:schema/@version` vstupního schématu, ne podle názvu adresáře balíčku.
     */
    public const DATA_VERSION = '1.4.3';

    public const NS_PODANI = 'http://schemas.cssz.cz/JMHZ/podani/1.0';
    public const NS_SOUHRN = 'http://schemas.cssz.cz/JMHZ/souhrn/1.0';
    public const NS_PVPOJ = 'http://schemas.cssz.cz/JMHZ/PVPOJ/1.0';
    public const NS_FORM = 'http://schemas.cssz.cz/JMHZ/form/1.0';

    private const BUNDLE = [
        'PVPOJ.xsd' =>
            '5bf8357aab60d8a27cac35625faaea2a52b72f1f4d9b3bf8c9d3e4c5163af6f8',
        'baseTypes2.xsd' =>
            '839973458fa82559dfb56114ef2e555523db64d5af9b4f203ece6e941f946660',
        'form.xsd' =>
            '5597b5ad9f01bd4a56a0eee7fdb8f1d2d30dd5a8bede6cac320c68fde08c7480',
        'formBezPriznaku.xsd' =>
            '242b08344fdcb9c41fb563168699437766b54fd2ee30d12b84c87d7caf6b2262',
        'formCinnostKS.xsd' =>
            '713ec54e94dd9be40523e1d3357e0b9a12de9a37d0bd420c3560400094140f3d',
        'formCommonTypes.xsd' =>
            '072d2e3002be26c602ccb23326647c1489fd734d1fb976bc8a50165148b5d881',
        'formJinyPrijem.xsd' =>
            '2daf24a0388f692912147a17f9234210bdbed921d5f0ffcebc0c7267b7755f76',
        'formMezinarodniPronajemSily.xsd' =>
            'd7c9fa004ca9a1f638eca632d565da0775ef7e45b5d145e59c6dfbdc88fc6d7a',
        'formOdlozenyPrijem.xsd' =>
            'b9fccabee047d69d5f9e8a633e8520f92af38c328cec172ca9ee1ae5045d7f16',
        'formOzpTpp.xsd' =>
            '213edd67e3e7b846b69b13405e6ad709c8a52088ee290434c08410897781a487',
        'formPestoun.xsd' =>
            'f2c4ad2e73b616e9dfbad4d9d23b6793644bf4918dcf08489b6049fd2137869f',
        'formVezen.xsd' =>
            '54f3d6eda6602ad958201320aa6ec2fb4a839239b0a7a6dd6d98b9e9e96a8cdd',
        'jmhzPodani.xsd' =>
            '228db1ee19d9e897d4f1f5f541d6c1c5e7e6c02d07ac7bbd33d987a35cd110f7',
        'souhrn.xsd' =>
            '4d5be0d5fd0a0fa2e6f7c0ba66a19ff2e9bb122a1c2c03e8d2858a6958a747f7',
    ];

    /**
     * Balíček XSD 1.5.0.4 pro vykazovaná období od 01/2027 ({@see JmhzSpecVersion}),
     * připnutý z `JMHZ_podani_1.5.0.4_xsd.zip` (MPSV, 24. 11. 2026). Verze datové věty
     * má tvar `XX.YY.ZZ` podle `xs:schema/@version` vstupního schématu (1.5.0.4).
     */
    public const PACKAGE_KEY_2027 = 'jmhz-1.5.0.4';
    public const DATA_VERSION_2027 = '1.5.0';
    public const NS_PODANI_2027 = 'http://schemas.cssz.cz/JMHZ/podani/2027';
    public const NS_FORM_2027 = 'http://schemas.cssz.cz/JMHZ/form/2027';

    /** @var array<string,string> soubor balíčku 1.5 → SHA-256 */
    private const BUNDLE_2027 = [
        'PVPOJ.xsd' =>
            '91c3efb7293bb32cd26147ca9fa5dff4b1cee794dc3cc91d879cf766e2f2527a',
        'baseTypes2.xsd' =>
            '839973458fa82559dfb56114ef2e555523db64d5af9b4f203ece6e941f946660',
        'form.xsd' =>
            '76608330e2e03a47ed9693ea8c50fa96f8dbbd9fe9bf0bd9b3e77c06b2d7d545',
        'formBezPriznaku.xsd' =>
            'a17da17778d972a6c0c6f430efaac7b705c08c6c81a5585621f598e9ad2b9aec',
        'formCinnostKS.xsd' =>
            'db4f0d5955f57d903cc7910bd9b16011541e8289b971b82508ef4837cc0b88ca',
        'formCommonTypes.xsd' =>
            'fe09f967e64ee7e3b9111c5eb427e9927a807459d907a98542e4d7de63bcee07',
        'formJinyPrijem.xsd' =>
            '0e26614dc0283eee9e0587846969d04d29471c0188b2b2708d84c42f1546de75',
        'formMezinarodniPronajemSily.xsd' =>
            '5513997edcf0a4bbb8d079ec079e3f806fd12e26d561a654a5e406da39f09d4a',
        'formOdlozenyPrijem.xsd' =>
            'cf8cb0783cc2f38a60f4ace044f6a1ac25c647dc9792feca63634612ba594ff2',
        'formOzpTpp.xsd' =>
            '7d6f31462e08ac82bb535b23483626700985be663fb82e1b9ff7416c4caddb8b',
        'formPestoun.xsd' =>
            '6a7fb7cd7d139e11ff1e30017b41eed3db55496133922c56e1f278142fdfdb92',
        'formVezen.xsd' =>
            '6ae985e5fa050a10e889a5add194f73713bb490f5409ff0dd25de00e6205da41',
        'jmhzPodani.xsd' =>
            '442c8b057afa4e6cf53c6a89a919d9a7a00b2d5e2e11514ad37a4d7e08bd9e5e',
        'simpleTypes.xsd' =>
            'f203b8c05c6c20eb3c90980c934f3db43ba3173e5c33649e46d92ff655a68652',
        'souhrn.xsd' =>
            '1e6634f65e5c3202019d76db09ef377ac44e9edf6d1fd54d3d68446df2934dd3',
    ];

    /** @return array{path:string,package_key:string,data_version:string,bundle_sha256:string} */
    public function entryPoint(): array
    {
        return $this->entryPointFor(JmhzSpecVersion::V2026);
    }

    /** Jmenný prostor kořene `jmhz` datové věty dané verze. */
    public static function podaniNamespaceFor(JmhzSpecVersion $version): string
    {
        return match ($version) {
            JmhzSpecVersion::V2026 => self::NS_PODANI,
            JmhzSpecVersion::V2027 => self::NS_PODANI_2027,
        };
    }

    public static function packageKeyFor(JmhzSpecVersion $version): string
    {
        return match ($version) {
            JmhzSpecVersion::V2026 => self::PACKAGE_KEY,
            JmhzSpecVersion::V2027 => self::PACKAGE_KEY_2027,
        };
    }

    /** Je schéma verze v téhle instalaci připnuté? */
    public static function isPinned(JmhzSpecVersion $version): bool
    {
        return match ($version) {
            JmhzSpecVersion::V2026 => true,
            JmhzSpecVersion::V2027 => count(self::BUNDLE_2027) > 0 && is_string(self::DATA_VERSION_2027),
        };
    }

    /** @return array{path:string,package_key:string,data_version:string,bundle_sha256:string} */
    public function entryPointFor(JmhzSpecVersion $version): array
    {
        if (!self::isPinned($version)) {
            throw new JmhzXmlException(
                JmhzSpecPackageCatalog::UNAVAILABLE_CODE,
                'Schéma měsíčního hlášení ' . $version->label() . ' v téhle verzi aplikace'
                    . ' zatím není, hlášení se proto nesestaví ani nezkontroluje.',
            );
        }
        $packageKey = self::packageKeyFor($version);
        [$bundle, $dataVersion] = match ($version) {
            JmhzSpecVersion::V2026 => [self::BUNDLE, self::DATA_VERSION],
            JmhzSpecVersion::V2027 => [self::BUNDLE_2027, (string) self::DATA_VERSION_2027],
        };
        $root = dirname(__DIR__, 5) . '/xsd/jmhz/' . $packageKey;
        $verified = [];
        foreach ($bundle as $name => $expectedHash) {
            $path = $root . '/' . $name;
            $actualHash = is_file($path) ? hash_file('sha256', $path) : false;
            if ($actualHash === false
                || !hash_equals($expectedHash, $actualHash)
            ) {
                throw new JmhzXmlException(
                    'jmhz_schema_integrity_failed',
                    'Předepsaný balíček XSD měsíčního hlášení chybí nebo má jiný otisk.',
                );
            }
            $verified[] = $name . ':' . $expectedHash;
        }

        return [
            'path' => $root . '/' . self::ENTRY_POINT,
            'package_key' => $packageKey,
            'data_version' => $dataVersion,
            'bundle_sha256' => hash('sha256', implode("\n", $verified)),
        ];
    }
}
