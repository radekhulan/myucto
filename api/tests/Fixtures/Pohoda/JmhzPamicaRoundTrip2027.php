<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Fixtures\Pohoda;

use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzAttributeProjection;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzAttributeScope;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzScenario1NormalizedDocument;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzSubmissionEnvelope;
use MyInvoice\Service\Payroll\Submission\Jmhz\Xml2027\JmhzScenario1Xml2027Serializer;
use MyInvoice\Tests\Fixtures\Payroll\JmhzScenario1Payload2027;

final class JmhzPamicaRoundTrip2027
{
    public const FIRST_PPV = '2000000000000000000011';
    public const OTHER_HPP_PPV = '2000000000000000000012';
    public const OTHER_DPP_PPV = '2000000000000000000013';

    public static function report(): string
    {
        $payload = JmhzScenario1Payload2027::full();
        $first = &$payload['people'][0];
        $first['summary']['income_total_czk'] = 43000;
        $first['summary']['advance_tax_czk'] = ['base' => 43000, 'computed' => 6450, 'after_credits' => 3880, 'bonus' => 0];
        $first['summary']['tax_credits_czk']['basic'] = 2570;
        $first['summary']['student_credit'] = ['amount_czk' => 0, 'doctoral' => false];
        unset($first['summary']['paragraph6_tax_czk'], $first['summary']['withholding_tax_czk'], $first['summary']['annual']);
        $first['employments'][0]['taxable_income_czk'] = 43000;
        $first['employments'][0]['identity'] = [
            'person_external_identifier' => SyntheticPohodaPayroll::JANA_OIC,
            'employment_external_identifier' => self::FIRST_PPV,
        ];

        $other = $first;
        $other['employee_id'] = 12;
        $other['summary']['income_total_czk'] = 45000;
        $other['summary']['taxpayer_declaration_signed'] = false;
        $other['summary']['taxpayer_declaration_signed_on'] = null;
        $other['summary']['advance_tax_czk'] = ['base' => 40000, 'computed' => 6000, 'after_credits' => 6000, 'bonus' => 0];
        $other['summary']['tax_credits_czk'] = [];
        $other['summary']['paragraph6_tax_czk'] = ['base' => 5000, 'withheld' => 750];
        unset($other['summary']['ozp_wage'], $other['summary']['student_credit']);
        $hpp = $first['employments'][0];
        $hpp['employment_id'] = 102;
        $hpp['taxable_income_czk'] = 40000;
        $hpp['identity'] = ['person_external_identifier' => '1000000001', 'employment_external_identifier' => self::OTHER_HPP_PPV];
        $dpp = $hpp;
        $dpp['employment_id'] = 103;
        $dpp['primary'] = false;
        $dpp['selector']['activity_code'] = 'T';
        $dpp['identity']['employment_external_identifier'] = self::OTHER_DPP_PPV;
        $dpp['taxable_income_czk'] = 0;
        $dpp['paragraph6_income_czk'] = 5000;
        $other['employments'] = [$hpp, $dpp];
        $payload['people'][] = $other;
        unset($first);

        return (new JmhzScenario1Xml2027Serializer())->serialize(
            new JmhzScenario1NormalizedDocument($payload),
            JmhzSubmissionEnvelope::create(
                '0195e2c4-1a2b-7c3d-8e4f-5a6b7c8d9e0f',
                [
                    101 => '0195e2c4-1a2b-7c3d-8e4f-5a6b7c8d9e10',
                    102 => '0195e2c4-1a2b-7c3d-8e4f-5a6b7c8d9e11',
                    103 => '0195e2c4-1a2b-7c3d-8e4f-5a6b7c8d9e12',
                ],
                '2027-02-05T09:30:00Z',
                'MyÚčto.cz',
                '0',
            ),
        );
    }

    public static function write(string $root, string $report): string
    {
        $source = SyntheticPohodaPayroll::write($root);
        $xml = str_replace(
            ['2026', SyntheticPohodaPayroll::JANA_ID_PPV, SyntheticPohodaPayroll::PETR_ID_PPV, '<OIC>1234567890</OIC>'],
            ['2027', self::FIRST_PPV, self::OTHER_DPP_PPV, '<OIC>1000000001</OIC>'],
            (string) file_get_contents($source),
        );
        $xml = str_replace('</mdbExport>', '<ZAMpomer><ID>3</ID><RefZAM>2</RefZAM><Poradi>2</Poradi><Cislo>2</Cislo><JeDPP>0</JeDPP>'
            . '<DatNast>2027-01-01</DatNast><TUvazek>40</TUvazek><IDPPV>' . self::OTHER_HPP_PPV . '</IDPPV></ZAMpomer>'
            . '<MZ><ID>31</ID><RefZAM>2</RefZAM><RefPomer>3</RefPomer><Rok>2027</Rok><RelMes>1</RelMes>'
            . '<HodFond>160</HodFond><HodOdpra>160</HodOdpra><KcHrubaM>40000</KcHrubaM><KcCistaM>29000</KcCistaM>'
            . '<Prohlas>0</Prohlas><KcSocZak>40000</KcSocZak><KcZdaM>40000</KcZdaM><KcZalDan>6000</KcZalDan></MZ>'
            . self::submissionRows(JmhzAttributeProjection::fromXml($report)) . '</mdbExport>', $xml);
        $filename = $root . '/91_mzdy.xml';
        file_put_contents($filename, $xml);

        return $filename;
    }

    private static function submissionRows(JmhzAttributeProjection $report): string
    {
        [$first, $hpp, $dpp] = $report->forms();
        return '<MH><ID>1</ID><Rok>2027</Rok><RelMesic>1</RelMesic><RelTyp>1</RelTyp><RelStavDP>7</RelStavDP>'
            . '<ElOdeslano>1</ElOdeslano><DatPod>2027-02-05T09:30:00</DatPod><DatPrij>2027-02-05T10:00:00</DatPrij>'
            . '<DataAll v="1">' . self::attributes($report->submission()) . '</DataAll></MH>'
            . '<MHitems><ID>1</ID><RefAg>1</RefAg><RefZAM>1</RefZAM><RefPomer>1</RefPomer><Soubeh>0</Soubeh><Data v="1">'
            . self::attributes($first) . '</Data></MHitems>'
            . '<MHitems><ID>2</ID><RefAg>1</RefAg><RefZAM>2</RefZAM><RefPomer>3</RefPomer><Soubeh>1</Soubeh><Data v="1">'
            . self::attributes($hpp) . self::attributes($dpp, 1) . '</Data></MHitems>';
    }

    private static function attributes(JmhzAttributeScope $scope, int $block = 0): string
    {
        $xml = $scope->bodies() === [] ? '' : '<a id="1" j="' . $block . '">' . $scope->bodies()[0] . '</a>';
        foreach ($scope->attributeIds() as $id) {
            foreach ($scope->all((string) $id) as $order => $occurrence) {
                $xml .= '<a id="' . $id . '" t="0" f="1" i="' . $order . '" j="' . $block . '">'
                    . htmlspecialchars($occurrence->value, ENT_XML1) . '</a>';
            }
        }

        return $xml;
    }
}
