<?php

namespace App\Domain\Stock\Audits\Actions;

use App\Models\CompanyAudit;
use App\Models\CompanyAuditItem;
use App\Models\CompanyProduct;
use RuntimeException;

/**
 * A product found on the rack that the sheet does not list.
 *
 * The sheet starts with what the records hold stock of, so a product the
 * records put at nothing is not on it — yet there it is on the shelf. It is
 * added here and then counted like any other line; whatever is found of it
 * is extra stock, booked when the audit is approved.
 *
 * It may be listed under another company: a product tagged to the wrong
 * company is still on this rack, and searching only this company's list is
 * how the same product gets entered twice. It is counted here and stays
 * listed where it is. What it may not be is on another audit still open —
 * each count's difference is applied when its audit is approved, so two open
 * counts of one product would apply the difference twice. One left uncounted
 * on an audit that has finished counting is free: it is not found yet, and
 * this may be the rack it is on.
 */
class AddAuditItem
{
    public function handle(CompanyAudit $audit, CompanyProduct $product): CompanyAuditItem
    {
        if (! $audit->isCounting()) {
            throw new RuntimeException('This audit has been finished. Send it back for a recount to add a product.');
        }

        if ($product->business_id !== $audit->business_id) {
            throw new RuntimeException('That product belongs to another business.');
        }

        $elsewhere = CompanyAuditItem::query()
            ->where('company_product_id', $product->id)
            ->where('company_audit_id', '!=', $audit->id)
            ->claimed()
            ->with('audit.company')
            ->first();

        if ($elsewhere !== null) {
            throw new RuntimeException("{$product->label()} is on the {$elsewhere->audit->company->name} audit, which is still open. Count it there, or finish that audit first.");
        }

        return CompanyAuditItem::firstOrCreate(
            ['company_audit_id' => $audit->id, 'company_product_id' => $product->id],
            ['business_id' => $audit->business_id],
        );
    }
}
