<?php

namespace App\Domain\Orders;

use App\Models\Order;
use App\Models\OrderReceiptLine;
use App\Support\Money;
use RuntimeException;

/**
 * The tax on a supplier's bill, entered as a percentage or as an amount.
 *
 * It is part of what the goods cost: owed to the supplier with the rest of the
 * bill, and shared over the lines by value so each batch costs what was really
 * paid for it. The rates stay as the supplier printed them, before tax.
 */
final class DeliveryTax
{
    private function __construct(
        public readonly ?string $percent,
        private readonly Money $amount,
    ) {}

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'tax' => ['nullable', 'string', 'max:20', 'regex:/^\s*(\d[\d,]*(\.\d{0,3})?|\.\d{1,3})\s*$/'],
            'tax_type' => ['nullable', 'in:percent,amount'],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return ['tax.regex' => 'Enter the tax as a number, such as 18 or 1250.50.'];
    }

    /**
     * What was typed. A form that says nothing of tax keeps what the delivery has.
     *
     * @param  array<string, mixed>  $data  tax and tax_type (percent or amount)
     */
    public static function from(array $data, Order $order): self
    {
        if (! array_key_exists('tax', $data)) {
            return new self($order->tax_percent, $order->taxTotal());
        }

        $typed = str_replace([',', ' '], '', (string) $data['tax']);
        $typed = str_starts_with($typed, '.') ? '0'.$typed : rtrim($typed, '.');

        if ($typed === '' || bccomp($typed, '0', 3) === 0) {
            return new self(null, Money::zero());
        }

        if (($data['tax_type'] ?? 'percent') === 'amount') {
            return new self(null, Money::of($typed));
        }

        if (bccomp($typed, '100', 3) > 0) {
            throw new RuntimeException('The tax cannot be more than 100%. To enter it in rupees, choose Rs.');
        }

        return new self(bcadd($typed, '0', 3), Money::zero());
    }

    /**
     * Writes each line's share, to the paisa and adding up to the whole.
     *
     * Shared by running total, so what rounding leaves over falls on no line
     * in particular and is never lost.
     */
    public function shareOver(Order $order): void
    {
        $order->load('receiptLines');

        $values = $order->receiptLines->map(fn (OrderReceiptLine $l) => $l->beforeTax($order->discount_percent));
        $goods = Money::sum($values);
        $tax = $this->percent === null ? $this->amount : $goods->percent($this->percent);

        if ($tax->greaterThan($goods)) {
            throw new RuntimeException("The tax (Rs. {$tax->format()}) is more than the goods (Rs. {$goods->format()}). Check it.");
        }

        $sofar = $given = Money::zero();

        foreach ($order->receiptLines as $i => $line) {
            $sofar = $sofar->plus($values[$i]);
            $upTo = $tax->isZero() ? Money::zero() : Money::of(bcadd(
                bcdiv(bcmul($tax->toDecimal(), $sofar->toDecimal(), 4), $goods->toDecimal(), 8), '0.005', 2));
            $share = $upTo->minus($given);
            $given = $upTo;

            if (! $line->tax->equals($share)) {
                $line->forceFill(['tax' => $share->toDecimal()])->save();
            }
        }
    }
}
