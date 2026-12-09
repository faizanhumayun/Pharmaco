<?php

namespace App\Support;

/**
 * An amount written out, as a cheque or an invoice says it:
 * "Rupees Four Thousand Four Hundred Eighty Only".
 *
 * The international scale (thousand, million), because that is how the
 * invoices the trade already prints say it. Paisa are said when there are any.
 */
class AmountInWords
{
    private const ONES = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten',
        'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];

    private const TENS = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];

    private const SCALE = ['', 'Thousand', 'Million', 'Billion'];

    public static function rupees(Money $amount): string
    {
        [$rupees, $paisa] = explode('.', $amount->absolute()->toDecimal());

        $words = 'Rupees '.self::number((int) $rupees);

        if ((int) $paisa > 0) {
            $words .= ' and '.self::number((int) $paisa).' Paisa';
        }

        return ($amount->isNegative() ? 'Minus ' : '').$words.' Only';
    }

    public static function number(int $n): string
    {
        if ($n === 0) {
            return 'Zero';
        }

        $parts = [];

        foreach (self::SCALE as $scale) {
            $chunk = $n % 1000;

            if ($chunk > 0) {
                array_unshift($parts, trim(self::hundreds($chunk).' '.$scale));
            }

            $n = intdiv($n, 1000);

            if ($n === 0) {
                break;
            }
        }

        return implode(' ', $parts);
    }

    private static function hundreds(int $n): string
    {
        $words = [];

        if ($n >= 100) {
            $words[] = self::ONES[intdiv($n, 100)].' Hundred';
            $n %= 100;
        }

        if ($n >= 20) {
            $words[] = self::TENS[intdiv($n, 10)].($n % 10 ? '-'.self::ONES[$n % 10] : '');
        } elseif ($n > 0) {
            $words[] = self::ONES[$n];
        }

        return implode(' ', $words);
    }
}
