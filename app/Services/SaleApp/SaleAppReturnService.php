<?php

namespace App\Services\SaleApp;

use App\Transaction;
use App\TransactionSellLine;
use App\Utils\TransactionUtil;
use Illuminate\Validation\ValidationException;

/**
 * Customer returns entered in the Sales App (negative qty lines).
 *
 * Same logic as the web "Sell Return": the returned quantity is booked against the
 * customer's latest final invoices that contain the item (TransactionUtil::addSellReturn),
 * so the stock is added back to the location, purchase-line mapping is updated and the
 * return appears under Sell Returns. No invoice with that item → the line is refused.
 */
class SaleAppReturnService
{
    public function __construct(protected TransactionUtil $transactionUtil) {}

    /**
     * @param  list<array{product_id:int, variation_id:int, base_qty:float, name?:string}>  $lines  base_qty > 0 (base unit)
     * @return list<array{id:int, invoice_no:string, parent_invoice_no:string}>
     */
    public function bookReturns(int $businessId, int $userId, int $contactId, array $lines): array
    {
        if ($lines === []) {
            return [];
        }

        // sale_id => [sell_line_id => extra base qty returned now]
        $plan = [];
        foreach ($lines as $line) {
            $need = (float) $line['base_qty'];
            $candidates = TransactionSellLine::query()
                ->join('transactions as t', 't.id', '=', 'transaction_sell_lines.transaction_id')
                ->where('t.business_id', $businessId)
                ->where('t.contact_id', $contactId)
                ->where('t.type', 'sell')
                ->where('t.status', 'final')
                ->whereNull('transaction_sell_lines.parent_sell_line_id')
                ->where('transaction_sell_lines.variation_id', (int) $line['variation_id'])
                ->whereRaw('transaction_sell_lines.quantity - COALESCE(transaction_sell_lines.quantity_returned, 0) > 0')
                ->orderByDesc('t.transaction_date')
                ->orderByDesc('transaction_sell_lines.id')
                ->select('transaction_sell_lines.*')
                ->limit(50)
                ->get();

            foreach ($candidates as $sl) {
                if ($need <= 0.00001) {
                    break;
                }
                $already = (float) ($plan[$sl->transaction_id][$sl->id] ?? 0);
                $free = (float) $sl->quantity - (float) $sl->quantity_returned - $already;
                if ($free <= 0) {
                    continue;
                }
                $take = min($free, $need);
                $plan[$sl->transaction_id][$sl->id] = $already + $take;
                $need -= $take;
            }

            if ($need > 0.00001) {
                $name = $line['name'] ?? ('item #'.$line['product_id']);
                throw ValidationException::withMessages([
                    'products' => ["Return of {$name}: no previous invoice for this customer has enough quantity to return (".rtrim(rtrim(number_format($need, 3), '0'), '.').' left). Returns must match an invoiced sale.'],
                ]);
            }
        }

        $created = [];
        foreach ($plan as $saleId => $byLine) {
            $sale = Transaction::with(['sell_lines', 'sell_lines.sub_unit'])->findOrFail($saleId);

            // addSellReturn() sets the TOTAL returned qty per line (in the line's unit)
            // and rebuilds the return total from the lines passed → pass every line that
            // has any return (old + new).
            $products = [];
            foreach ($sale->sell_lines as $sl) {
                if (! empty($sl->parent_sell_line_id)) {
                    continue;
                }
                $totalBase = (float) $sl->quantity_returned + (float) ($byLine[$sl->id] ?? 0);
                if ($totalBase <= 0) {
                    continue;
                }
                $mult = ! empty($sl->sub_unit) ? max(0.0001, (float) $sl->sub_unit->base_unit_multiplier) : 1.0;
                $products[] = [
                    'sell_line_id' => $sl->id,
                    'quantity' => round($totalBase / $mult, 4),
                    'unit_price_inc_tax' => (float) $sl->unit_price_inc_tax * $mult,
                ];
            }

            $return = $this->transactionUtil->addSellReturn([
                'transaction_id' => $sale->id,
                'products' => $products,
            ], $businessId, $userId, false);

            $created[] = [
                'id' => (int) $return->id,
                'invoice_no' => (string) $return->invoice_no,
                'parent_invoice_no' => (string) $sale->invoice_no,
            ];
        }

        return $created;
    }
}
