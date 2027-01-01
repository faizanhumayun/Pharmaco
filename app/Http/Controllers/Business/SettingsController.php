<?php

namespace App\Http\Controllers\Business;

use App\Domain\Businesses\Actions\SetBusinessLogo;
use App\Domain\Businesses\Actions\SetPaymentMethods;
use App\Domain\Businesses\Actions\UpdateBusiness;
use App\Enums\AccentColour;
use App\Enums\ReceiptFormat;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\BusinessPaymentMethod;
use App\Models\PaymentMethod;
use App\Support\SlipText;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The settings a business looks after itself.
 *
 * Its own details and how its counter behaves — the things an owner changes
 * without asking anyone. What the platform decides for them, and what the
 * books would be rewritten by, stays in the back office: the name the platform
 * knows it by, its kind, its currency and its timezone all belong there,
 * because a timezone is which calendar day a sale fell on.
 */
class SettingsController extends Controller
{
    /** The page's sections, down its side as on the Daily Log. */
    public const SECTIONS = ['details', 'printing', 'colour', 'expiry', 'payments', 'fixed'];

    public function edit(Request $request, Business $business): View
    {
        $this->authorize('configure', $business);

        return view('business.settings.edit', [
            'business' => $business,
            'section' => $this->section($request),
            'formats' => ReceiptFormat::cases(),
            // The platform's list, and which of it this business has on.
            'paymentMethods' => PaymentMethod::query()->active()->orderBy('sort_order')->get()->groupBy('kind'),
            'mine' => BusinessPaymentMethod::forBusiness($business)->get()->keyBy('payment_method_id'),
        ]);
    }

    /** Which wallets and banks this business is paid through. */
    public function paymentMethods(
        Request $request,
        Business $business,
        SetPaymentMethods $action,
    ): RedirectResponse {
        $this->authorize('configure', $business);

        $data = $request->validate([
            'methods' => ['nullable', 'array'],
            'methods.*' => ['integer'],
            'titles' => ['nullable', 'array'],
            'titles.*' => ['nullable', 'string', 'max:160'],
        ]);

        $action->handle($business, $data['methods'] ?? [], $data['titles'] ?? [], $request->user());

        return redirect()
            ->route('businesses.settings.edit', [$business, 'section' => 'payments'])
            ->with('status', 'Payment methods saved.');
    }

    public function update(Request $request, Business $business, UpdateBusiness $action, SetBusinessLogo $logo): RedirectResponse
    {
        $this->authorize('configure', $business);

        $data = $request->validate([
            'address' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:160'],
            'ntn' => ['nullable', 'string', 'max:40'],
            'drug_licence_no' => ['nullable', 'string', 'max:60'],
            'drug_licence_expires_on' => ['nullable', 'date'],
            'invoice_warranty' => ['nullable', 'string', 'max:3000'],
            'invoice_columns' => ['nullable', 'array'],
            'invoice_columns.*' => ['string', Rule::in(array_keys(Business::INVOICE_COLUMNS))],
            'receipt_format' => ['required', Rule::enum(ReceiptFormat::class)],
            'expiry_alert_months' => ['nullable', 'integer', 'min:1', 'max:36'],
            'accent' => ['nullable', Rule::enum(AccentColour::class)],
            'receipt_footer' => ['nullable', 'string', 'max:4000'],
            'pos_net_bill' => ['nullable', 'boolean'],
            'pos_print' => ['nullable', 'boolean'],
            'pos_balance' => ['nullable', 'boolean'],
            'bill_show_generic' => ['nullable', 'boolean'],
            'logo' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:5120', 'dimensions:max_width=5000,max_height=5000'],
            'remove_logo' => ['nullable', 'boolean'],
        ], [
            'logo.mimes' => 'The logo must be a PNG, JPG or WEBP picture.',
            'logo.max' => 'The logo must be smaller than 5 MB.',
            'logo.uploaded' => 'The logo could not be uploaded. Choose a smaller picture.',
            'logo.dimensions' => 'The logo is too large. Choose a picture up to 5000 pixels wide and tall.',
        ]);
        unset($data['logo'], $data['remove_logo']);

        // An unticked box sends nothing, and nothing means off.
        // Written in an editor: kept to line breaks, bold, italic and underline.
        $data['receipt_footer'] = SlipText::clean($data['receipt_footer'] ?? null);

        // The page lists the columns to show; what is kept is the ones not
        // ticked. Only when the form carried the boxes at all, so a form
        // without them does not hide every column.
        if ($request->boolean('invoice_columns_sent')) {
            $data['invoice_hidden_columns'] = array_values(array_diff(array_keys(Business::INVOICE_COLUMNS), $data['invoice_columns'] ?? []));
        }
        unset($data['invoice_columns']);

        foreach (['pos_net_bill', 'pos_print', 'pos_balance', 'bill_show_generic'] as $switch) {
            $data[$switch] = $request->boolean($switch);
        }

        $action->handle($business, $data);

        if ($request->hasFile('logo') || $request->boolean('remove_logo')) {
            $logo->handle($business, $request->file('logo'), $request->user());
        }

        // Back to the section that was saved, not to the top.
        return redirect()
            ->route('businesses.settings.edit', [$business, 'section' => $this->section($request)])
            ->with('status', 'Settings saved.');
    }

    /** The section asked for, or the first. */
    private function section(Request $request): string
    {
        $asked = (string) $request->input('section');

        return in_array($asked, self::SECTIONS, true) ? $asked : 'details';
    }
}
