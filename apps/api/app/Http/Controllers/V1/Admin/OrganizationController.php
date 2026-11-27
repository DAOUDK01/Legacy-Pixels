<?php

namespace App\Http\Controllers\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\PayrollRun;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Ctx;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Organization settings (specification section 15): name, IANA timezone and ISO 4217 payroll currency.
 * Responses use the organization's allow-listed API shape only — operational settings, service-account
 * keys and tokens are never serialized.
 */
class OrganizationController extends Controller
{
    /** Active ISO 4217 alphabetic codes. */
    private const CURRENCIES = [
        'AED', 'AFN', 'ALL', 'AMD', 'ANG', 'AOA', 'ARS', 'AUD', 'AWG', 'AZN', 'BAM', 'BBD', 'BDT', 'BGN', 'BHD', 'BIF', 'BMD', 'BND', 'BOB', 'BOV',
        'BRL', 'BSD', 'BTN', 'BWP', 'BYN', 'BZD', 'CAD', 'CDF', 'CHE', 'CHF', 'CHW', 'CLF', 'CLP', 'CNY', 'COP', 'COU', 'CRC', 'CUP', 'CVE', 'CZK',
        'DJF', 'DKK', 'DOP', 'DZD', 'EGP', 'ERN', 'ETB', 'EUR', 'FJD', 'FKP', 'GBP', 'GEL', 'GHS', 'GIP', 'GMD', 'GNF', 'GTQ', 'GYD', 'HKD', 'HNL',
        'HTG', 'HUF', 'IDR', 'ILS', 'INR', 'IQD', 'IRR', 'ISK', 'JMD', 'JOD', 'JPY', 'KES', 'KGS', 'KHR', 'KMF', 'KPW', 'KRW', 'KWD', 'KYD', 'KZT',
        'LAK', 'LBP', 'LKR', 'LRD', 'LSL', 'LYD', 'MAD', 'MDL', 'MGA', 'MKD', 'MMK', 'MNT', 'MOP', 'MRU', 'MUR', 'MVR', 'MWK', 'MXN', 'MXV', 'MYR',
        'MZN', 'NAD', 'NGN', 'NIO', 'NOK', 'NPR', 'NZD', 'OMR', 'PAB', 'PEN', 'PGK', 'PHP', 'PKR', 'PLN', 'PYG', 'QAR', 'RON', 'RSD', 'RUB', 'RWF',
        'SAR', 'SBD', 'SCR', 'SDG', 'SEK', 'SGD', 'SHP', 'SLE', 'SOS', 'SRD', 'SSP', 'STN', 'SVC', 'SYP', 'SZL', 'THB', 'TJS', 'TMT', 'TND', 'TOP',
        'TRY', 'TTD', 'TWD', 'TZS', 'UAH', 'UGX', 'USD', 'USN', 'UYI', 'UYU', 'UYW', 'UZS', 'VED', 'VES', 'VND', 'VUV', 'WST', 'XAF', 'XCD', 'XCG',
        'XOF', 'XPF', 'YER', 'ZAR', 'ZMW', 'ZWG',
    ];

    public function show(): JsonResponse
    {
        if (! Authz::can('admin.settings') && ! Authz::can('policy.read')) {
            Api::forbidden('Administration access required.');
        }

        return response()->json(Ctx::org()->toApi() + ['canEdit' => Authz::can('admin.settings')]);
    }

    public function update(Request $request): JsonResponse
    {
        Authz::require('admin.settings');
        Api::input($request, [
            'name' => 'nullable|string|max:120',
            'timezone' => 'nullable|string|max:64',
            'payrollCurrency' => 'nullable|string|max:8',
        ]);
        // A key that is present must be valid, including when it was sent blank.
        $body = $request->json()->all();
        $changes = [];
        $errors = [];
        if (array_key_exists('name', $body)) {
            $name = trim((string) ($body['name'] ?? ''));
            if ($name === '') {
                $errors['name'] = 'Name is required.';
            }
            $changes['name'] = $name;
        }
        if (array_key_exists('timezone', $body)) {
            $timezone = trim((string) ($body['timezone'] ?? ''));
            if (! in_array($timezone, timezone_identifiers_list(), true)) {
                $errors['timezone'] = 'Enter a valid IANA timezone, e.g. Asia/Karachi.';
            }
            $changes['timezone'] = $timezone;
        }
        if (array_key_exists('payrollCurrency', $body)) {
            $currency = trim((string) ($body['payrollCurrency'] ?? ''));
            if (! preg_match('/^[A-Z]{3}$/', $currency) || ! in_array($currency, self::CURRENCIES, true)) {
                $errors['payrollCurrency'] = 'Use an ISO 4217 code like PKR.';
            }
            $changes['payroll_currency'] = $currency;
        }
        if ($errors) {
            Api::validation($errors);
        }

        $org = DB::transaction(function () use ($changes): Organization {
            $org = Organization::query()->whereKey(Ctx::orgId())->lockForUpdate()->firstOrFail();
            $before = $org->toApi();
            if (isset($changes['payroll_currency']) && $changes['payroll_currency'] !== $org->payroll_currency
                && PayrollRun::query()->whereIn('state', ['DRAFT', 'UNDER_REVIEW'])->whereNull('superseded_at')->exists()) {
                Api::policyBlocked('Finish or reopen the open payroll run before changing the payroll currency.');
            }
            $org->forceFill($changes);
            if ($org->isDirty()) {
                $org->save();
                $after = $org->toApi();
                Audit::log('organization.update', 'Organization', $org->id, [
                    'before' => array_diff_assoc($before, $after),
                    'after' => array_diff_assoc($after, $before),
                ]);
            }

            return $org;
        });
        Ctx::get()->org = $org;

        return response()->json($org->toApi());
    }
}
