<?php

namespace App\Support\Setup;

use NumberFormatter;

/**
 * The settings a country starts with on the setup page: currency (from the intl extension's region data), number
 * grouping, invoice tax, date format, phone numbers, the customer ID labels and local payment methods, plus the
 * country's own language when the panel has it.
 * Every value stays editable on the page and later in App settings and Billing settings.
 */
final readonly class CountryDefaults
{
    /**
     * Phone country code, shortest and longest national number (without the country code or the leading 0), date
     * format, tax ID label and business ID label, for the countries ISPGrid knows. Other countries get the currency
     * only, and the phone code is typed on the page.
     *
     * @var array<string, array{0: string, 1: int, 2: int, 3: string, 4: string, 5: string}>
     */
    private const COUNTRIES = [
        'IN' => ['+91', 10, 10, 'd/m/Y', 'GSTIN', 'PAN'],
        'NP' => ['+977', 10, 10, 'd/m/Y', 'PAN', ''],
        'BD' => ['+880', 10, 10, 'd/m/Y', 'BIN', 'TIN'],
        'PK' => ['+92', 10, 10, 'd/m/Y', 'NTN', ''],
        'LK' => ['+94', 9, 9, 'd/m/Y', 'VAT number', ''],
        'AE' => ['+971', 9, 9, 'd/m/Y', 'TRN', ''],
        'SA' => ['+966', 9, 9, 'd/m/Y', 'VAT number', ''],
        'QA' => ['+974', 8, 8, 'd/m/Y', 'Tax ID', ''],
        'OM' => ['+968', 8, 8, 'd/m/Y', 'VAT number', ''],
        'KW' => ['+965', 8, 8, 'd/m/Y', 'Tax ID', ''],
        'BH' => ['+973', 8, 8, 'd/m/Y', 'VAT number', ''],
        'US' => ['+1', 10, 10, 'm/d/Y', 'Tax ID', ''],
        'CA' => ['+1', 10, 10, 'Y-m-d', 'GST/HST number', ''],
        'GB' => ['+44', 10, 10, 'd/m/Y', 'VAT number', 'Company number'],
        'IE' => ['+353', 9, 9, 'd/m/Y', 'VAT number', ''],
        'AU' => ['+61', 9, 9, 'd/m/Y', 'ABN', ''],
        'NZ' => ['+64', 8, 10, 'd/m/Y', 'GST number', ''],
        'DE' => ['+49', 10, 11, 'd.m.Y', 'VAT number', ''],
        'FR' => ['+33', 9, 9, 'd/m/Y', 'VAT number', ''],
        'IT' => ['+39', 9, 10, 'd/m/Y', 'VAT number', ''],
        'ES' => ['+34', 9, 9, 'd/m/Y', 'VAT number', ''],
        'NL' => ['+31', 9, 9, 'd-m-Y', 'VAT number', ''],
        'ZA' => ['+27', 9, 9, 'Y-m-d', 'VAT number', ''],
        'NG' => ['+234', 10, 10, 'd/m/Y', 'TIN', ''],
        'KE' => ['+254', 9, 9, 'd/m/Y', 'KRA PIN', ''],
        'GH' => ['+233', 9, 9, 'd/m/Y', 'TIN', ''],
        'UG' => ['+256', 9, 9, 'd/m/Y', 'TIN', ''],
        'TZ' => ['+255', 9, 9, 'd/m/Y', 'TIN', ''],
        'EG' => ['+20', 10, 10, 'd/m/Y', 'Tax ID', ''],
        'IQ' => ['+964', 10, 10, 'd/m/Y', 'Tax ID', ''],
        'JO' => ['+962', 9, 9, 'd/m/Y', 'Tax number', ''],
        'LB' => ['+961', 7, 8, 'd/m/Y', 'VAT number', ''],
        'LY' => ['+218', 9, 9, 'd/m/Y', 'Tax ID', ''],
        'YE' => ['+967', 9, 9, 'd/m/Y', 'Tax ID', ''],
        'MA' => ['+212', 9, 9, 'd/m/Y', 'ICE', ''],
        'DZ' => ['+213', 9, 9, 'd/m/Y', 'NIF', ''],
        'TN' => ['+216', 8, 8, 'd/m/Y', 'Tax ID', ''],
        'ID' => ['+62', 9, 12, 'd/m/Y', 'NPWP', ''],
        'MY' => ['+60', 9, 10, 'd/m/Y', 'SST number', ''],
        'SG' => ['+65', 8, 8, 'd/m/Y', 'GST number', ''],
        'PH' => ['+63', 10, 10, 'm/d/Y', 'TIN', ''],
        'TH' => ['+66', 9, 9, 'd/m/Y', 'Tax ID', ''],
        'VN' => ['+84', 9, 10, 'd/m/Y', 'Tax ID', ''],
        'TR' => ['+90', 10, 10, 'd.m.Y', 'Tax ID', ''],
        'BR' => ['+55', 10, 11, 'd/m/Y', 'CNPJ', 'CPF'],
        'MX' => ['+52', 10, 10, 'd/m/Y', 'RFC', ''],
    ];

    /** Countries that group digits in lakhs and crores (12,34,567). */
    private const INDIAN_GROUPING = ['IN', 'NP', 'BD', 'PK'];

    /** Countries that group with dots and use a decimal comma (1.234.567,00). */
    private const DOT_GROUPING = ['BR', 'ID'];

    /** The country's own language, when the panel has it. The setup page mentions it but never switches to it. */
    private const LANGUAGES = [
        'IN' => 'hi', 'BD' => 'bn', 'BR' => 'pt_BR', 'ID' => 'id', 'PK' => 'ur',
        'SA' => 'ar', 'AE' => 'ar', 'QA' => 'ar', 'OM' => 'ar', 'KW' => 'ar', 'BH' => 'ar', 'EG' => 'ar', 'IQ' => 'ar',
        'JO' => 'ar', 'LB' => 'ar', 'LY' => 'ar', 'YE' => 'ar', 'MA' => 'ar', 'DZ' => 'ar', 'TN' => 'ar',
    ];

    /** Symbols that replace the intl one: the invoice PDF font has no taka sign, and Tk is how bills write it. */
    private const SYMBOLS = ['BD' => 'Tk'];

    /** Decimals that replace the intl ones: rupiah and Pakistani rupee prices and bills carry no cents. */
    private const DECIMALS = ['ID' => 0, 'PK' => 0];

    /**
     * The one tax ISP bills carry (name and rate in %), for countries where it is known: Bangladesh charges VAT at the
     * reduced 5% on internet service, Indonesia charges PPN at 12% on a base of 11/12 of the price, which is 11% of
     * the price, and Pakistan's provinces charge sales tax on internet at 19.5%. Arab countries with a VAT or sales
     * tax get its standard rate; Iraq's 20% telecom tax is left out while its courts and ministries disagree on it.
     * India has its own GST step.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const TAXES = [
        'BD' => ['VAT', '5'], 'ID' => ['PPN', '11'], 'PK' => ['Sales tax', '19.5'],
        'SA' => ['VAT', '15'], 'AE' => ['VAT', '5'], 'OM' => ['VAT', '5'], 'BH' => ['VAT', '10'], 'EG' => ['VAT', '14'],
        'JO' => ['Sales tax', '16'], 'LB' => ['VAT', '11'], 'MA' => ['VAT', '20'], 'DZ' => ['VAT', '19'], 'TN' => ['VAT', '19'],
    ];

    /**
     * The staff payment methods that only make sense in one country (wallets and national payment apps). The setup
     * page turns on the chosen country's and turns off the others'.
     *
     * @var array<string, list<string>>
     */
    public const LOCAL_PAYMENT_METHODS = [
        'IN' => ['UPI'],
        'BD' => ['bKash', 'Nagad'],
        'BR' => ['Pix', 'Boleto'],
        'ID' => ['QRIS', 'DANA', 'GoPay', 'OVO'],
        'PK' => ['JazzCash', 'Easypaisa'],
        'SA' => ['mada', 'SADAD'],
        'EG' => ['Fawry', 'Vodafone Cash', 'InstaPay'],
        'JO' => ['CliQ', 'eFAWATEERcom'],
        'IQ' => ['ZainCash', 'Qi Card'],
    ];

    public function __construct(
        public string $country,
        public string $currencyCode,
        public string $currencySymbol,
        public int $currencyDecimals,
        public string $numberGrouping,
        public string $dateFormat,
        public string $phoneCode,
        public int $phoneMin,
        public int $phoneMax,
        public string $taxIdLabel,
        public string $businessIdLabel,
        public ?string $locale = null,
        public string $taxName = 'VAT',
        public string $taxRate = '',
    ) {}

    public static function for(string $country): self
    {
        $country = strtoupper($country);
        [$phoneCode, $phoneMin, $phoneMax, $dateFormat, $taxIdLabel, $businessIdLabel] = self::COUNTRIES[$country] ?? ['', 10, 10, 'd/m/Y', 'Tax ID', ''];
        $currency = new NumberFormatter('en_'.$country, NumberFormatter::CURRENCY);
        $locale = self::LANGUAGES[$country] ?? null;
        [$taxName, $taxRate] = self::TAXES[$country] ?? ['VAT', ''];

        return new self(
            country: $country,
            currencyCode: (string) $currency->getTextAttribute(NumberFormatter::CURRENCY_CODE),
            currencySymbol: self::SYMBOLS[$country] ?? (string) $currency->getSymbol(NumberFormatter::CURRENCY_SYMBOL),
            currencyDecimals: self::DECIMALS[$country] ?? max(0, min(3, (int) $currency->getAttribute(NumberFormatter::FRACTION_DIGITS))),
            numberGrouping: match (true) {
                in_array($country, self::INDIAN_GROUPING, true) => 'indian',
                in_array($country, self::DOT_GROUPING, true) => 'dot',
                default => 'international',
            },
            dateFormat: $dateFormat,
            phoneCode: $phoneCode,
            phoneMin: $phoneMin,
            phoneMax: $phoneMax,
            taxIdLabel: $taxIdLabel,
            businessIdLabel: $businessIdLabel,
            locale: $locale !== null && array_key_exists($locale, (array) config('app.locales')) ? $locale : null,
            taxName: $taxName,
            taxRate: $taxRate,
        );
    }

    /**
     * Whether ISPGrid knows this country's phone numbers (else the page asks for the code).
     */
    public static function knows(string $country): bool
    {
        return isset(self::COUNTRIES[strtoupper($country)]);
    }
}
