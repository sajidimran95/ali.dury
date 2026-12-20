<?php

namespace App\Services;

use App\Brands;
use App\Category;
use App\Contact;
use App\CrossStoreStockLog;
use App\CustomerGroup;
use App\Product;
use App\ProductVariation;
use App\SellingPriceGroup;
use App\Unit;
use App\User;
use App\Variation;
use App\VariationLocationDetails;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class CrossStoreSyncService
{
    /** Prevent echo loops when applying an inbound sync. */
    protected static bool $receiving = false;

    public static function isReceiving(): bool
    {
        return self::$receiving;
    }

    public function enabled(): bool
    {
        return (bool) config('cross_store_sync.enabled')
            && config('cross_store_sync.peer_url')
            && config('cross_store_sync.token');
    }

    public function pushProductCreated(int $productId): void
    {
        if (! $this->enabled() || self::$receiving) {
            return;
        }

        $product = Product::with(['unit', 'brand', 'category', 'variations.product_variation'])
            ->find($productId);

        if (! $product || empty(trim((string) $product->sku))) {
            return;
        }

        $payload = [
            'sku' => $product->sku,
            'name' => $product->name,
            'type' => $product->type,
            'barcode_type' => $product->barcode_type,
            'enable_stock' => (int) $product->enable_stock,
            'not_for_selling' => (int) $product->not_for_selling,
            'tax_type' => $product->tax_type,
            'weight' => $product->weight,
            'product_description' => $product->product_description,
            'alert_quantity' => $product->alert_quantity,
            'unit' => $product->unit ? [
                'actual_name' => $product->unit->actual_name,
                'short_name' => $product->unit->short_name,
                'allow_decimal' => (int) $product->unit->allow_decimal,
            ] : null,
            'brand_name' => $product->brand->name ?? null,
            'category_name' => $product->category->name ?? null,
            'variations' => $product->variations->map(function (Variation $variation) {
                return [
                    'sub_sku' => $variation->sub_sku,
                    'name' => $variation->name,
                    'product_variation_name' => optional($variation->product_variation)->name ?: 'DUMMY',
                    'is_dummy' => (int) (optional($variation->product_variation)->is_dummy ?? 1),
                    'default_purchase_price' => $variation->default_purchase_price,
                    'dpp_inc_tax' => $variation->dpp_inc_tax,
                    'profit_percent' => $variation->profit_percent,
                    'default_sell_price' => $variation->default_sell_price,
                    'sell_price_inc_tax' => $variation->sell_price_inc_tax,
                ];
            })->values()->all(),
        ];

        $this->postToPeer('/api/cross-store/product', $payload);
    }

    public function pushStockDelta(int $productId, int $variationId, float $qtyDelta): void
    {
        if (! $this->enabled() || self::$receiving || $qtyDelta == 0.0) {
            return;
        }

        $product = Product::withTrashed()->find($productId);
        $variation = Variation::withTrashed()->find($variationId);

        if (! $product || ! $variation || empty(trim((string) $product->sku))) {
            return;
        }

        if ((int) $product->enable_stock !== 1) {
            return;
        }

        $this->postToPeer('/api/cross-store/stock', [
            'sku' => $product->sku,
            'sub_sku' => $variation->sub_sku,
            'qty_delta' => $qtyDelta,
            'source_site' => (string) config('cross_store_sync.site_name', config('app.name')),
        ]);
    }

    /**
     * Push customer/both contact create+update to peer (matched by contact_id / mobile / email).
     */
    public function pushCustomer(int $contactId): void
    {
        if (! $this->enabled() || self::$receiving) {
            return;
        }

        $contact = Contact::find($contactId);
        if (! $contact || ! in_array($contact->type, ['customer', 'both'], true)) {
            return;
        }

        $contact->refresh();

        $mobile = $this->normalizeCustomerMobile($contact->mobile ?? '');
        $email = trim((string) ($contact->email ?? ''));
        $contactCode = trim((string) ($contact->contact_id ?? ''));

        // Need at least one stable match key
        if ($contactCode === '' && $mobile === '' && $email === '') {
            // Auto-heal blank contact_id so update/create can sync
            $contact->contact_id = $this->nextUniqueContactCode(
                (int) $contact->business_id,
                (int) $contact->id
            );
            $contact->save();
            $contactCode = trim((string) $contact->contact_id);
        }

        $groupName = null;
        if (! empty($contact->customer_group_id)) {
            $groupName = CustomerGroup::where('id', $contact->customer_group_id)->value('name');
        }

        $this->postToPeer('/api/cross-store/customer', [
            'contact_id' => $contactCode,
            'type' => $contact->type,
            'supplier_business_name' => $contact->supplier_business_name,
            'prefix' => $contact->prefix,
            'first_name' => $contact->first_name,
            'middle_name' => $contact->middle_name,
            'last_name' => $contact->last_name,
            'name' => $contact->name,
            'email' => $email !== '' ? $email : null,
            'mobile' => $mobile,
            'landline' => $contact->landline,
            'alternate_number' => $contact->alternate_number,
            'tax_number' => $contact->tax_number,
            'city' => $contact->city,
            'state' => $contact->state,
            'country' => $contact->country,
            'address_line_1' => $contact->address_line_1,
            'address_line_2' => $contact->address_line_2,
            'zip_code' => $contact->zip_code,
            'shipping_address' => $contact->shipping_address,
            'position' => $contact->position,
            'dob' => $contact->dob,
            'land_mark' => $contact->land_mark,
            'street_name' => $contact->street_name,
            'building_number' => $contact->building_number,
            'additional_number' => $contact->additional_number,
            'pay_term_number' => $contact->pay_term_number,
            'pay_term_type' => $contact->pay_term_type,
            'credit_limit' => $contact->credit_limit,
            'contact_status' => $contact->contact_status ?: 'active',
            'customer_group_name' => $groupName,
            'custom_field1' => $contact->custom_field1,
            'custom_field2' => $contact->custom_field2,
            'custom_field3' => $contact->custom_field3,
            'custom_field4' => $contact->custom_field4,
            'source_site' => (string) config('cross_store_sync.site_name', config('app.name')),
        ]);

        cache()->forget('cross_store_customer_match_status');
    }

    /**
     * Push customer delete to peer (peer skips delete if that contact has sales).
     */
    public function pushCustomerDeleted(Contact $contact): void
    {
        if (! $this->enabled() || self::$receiving) {
            return;
        }

        if (! in_array($contact->type, ['customer', 'both'], true)) {
            return;
        }

        $contactCode = trim((string) ($contact->contact_id ?? ''));
        $mobile = $this->normalizeCustomerMobile($contact->mobile ?? '');
        $email = trim((string) ($contact->email ?? ''));

        if ($contactCode === '' && $mobile === '' && $email === '') {
            return;
        }

        $this->postToPeer('/api/cross-store/customer-delete', [
            'contact_id' => $contactCode,
            'mobile' => $mobile,
            'email' => $email,
            'name' => $contact->name,
            'source_site' => (string) config('cross_store_sync.site_name', config('app.name')),
        ]);

        cache()->forget('cross_store_customer_match_status');
    }

    /**
     * Soft-delete matched customer on this store if it has no sales/transactions.
     */
    public function receiveCustomerDeleted(array $payload): array
    {
        self::$receiving = true;

        try {
            $businessId = (int) config('cross_store_sync.business_id');
            $contactCode = trim((string) ($payload['contact_id'] ?? ''));
            $mobile = $this->normalizeCustomerMobile($payload['mobile'] ?? '');
            $email = trim((string) ($payload['email'] ?? ''));

            $contact = $this->findSyncedContact($businessId, $contactCode, $mobile, $email);
            if (! $contact) {
                return ['success' => true, 'message' => 'Customer not found on peer; nothing to delete.'];
            }

            if (! empty($contact->is_default)) {
                return ['success' => false, 'message' => 'Default contact cannot be deleted.'];
            }

            $txnCount = \App\Transaction::where('business_id', $businessId)
                ->where('contact_id', $contact->id)
                ->count();

            if ($txnCount > 0) {
                return [
                    'success' => false,
                    'message' => 'Customer has sales/transactions; not deleted on peer.',
                    'blocked' => true,
                    'contact_id' => $contact->id,
                ];
            }

            $contact->delete();
            cache()->forget('cross_store_customer_match_status');

            return [
                'success' => true,
                'message' => 'Customer deleted on peer.',
                'contact_id' => $contact->id,
            ];
        } catch (\Throwable $e) {
            Log::error('Cross-store receiveCustomerDeleted failed: '.$e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return ['success' => false, 'message' => $e->getMessage()];
        } finally {
            self::$receiving = false;
        }
    }

    public function receiveCustomer(array $payload): array
    {
        self::$receiving = true;

        try {
            $businessId = (int) config('cross_store_sync.business_id');
            $contactCode = trim((string) ($payload['contact_id'] ?? ''));
            $mobile = $this->normalizeCustomerMobile($payload['mobile'] ?? '');
            $email = trim((string) ($payload['email'] ?? ''));
            $type = in_array(($payload['type'] ?? 'customer'), ['customer', 'both', 'supplier'], true)
                ? $payload['type']
                : 'customer';

            if (! in_array($type, ['customer', 'both'], true)) {
                return ['success' => false, 'message' => 'Only customer/both contacts are synced.'];
            }

            if ($contactCode === '' && $mobile === '' && $email === '') {
                return ['success' => false, 'message' => 'contact_id, mobile or email required.'];
            }

            $contact = $this->findSyncedContact($businessId, $contactCode, $mobile, $email);

            $data = [
                'type' => $type,
                'supplier_business_name' => $payload['supplier_business_name'] ?? null,
                'prefix' => $payload['prefix'] ?? null,
                'first_name' => $payload['first_name'] ?? null,
                'middle_name' => $payload['middle_name'] ?? null,
                'last_name' => $payload['last_name'] ?? null,
                'name' => $payload['name'] ?? null,
                'email' => $email !== '' ? $email : null,
                'mobile' => $mobile !== '' ? $mobile : '',
                'landline' => $payload['landline'] ?? null,
                'alternate_number' => $payload['alternate_number'] ?? null,
                'tax_number' => $payload['tax_number'] ?? null,
                'city' => $payload['city'] ?? null,
                'state' => $payload['state'] ?? null,
                'country' => $payload['country'] ?? null,
                'address_line_1' => $payload['address_line_1'] ?? null,
                'address_line_2' => $payload['address_line_2'] ?? null,
                'zip_code' => $payload['zip_code'] ?? null,
                'shipping_address' => $payload['shipping_address'] ?? null,
                'position' => $payload['position'] ?? null,
                'dob' => $payload['dob'] ?? null,
                'land_mark' => $payload['land_mark'] ?? null,
                'street_name' => $payload['street_name'] ?? null,
                'building_number' => $payload['building_number'] ?? null,
                'additional_number' => $payload['additional_number'] ?? null,
                'pay_term_number' => $payload['pay_term_number'] ?? null,
                'pay_term_type' => $payload['pay_term_type'] ?? null,
                'credit_limit' => $payload['credit_limit'] ?? null,
                'contact_status' => $payload['contact_status'] ?? 'active',
                'custom_field1' => $payload['custom_field1'] ?? null,
                'custom_field2' => $payload['custom_field2'] ?? null,
                'custom_field3' => $payload['custom_field3'] ?? null,
                'custom_field4' => $payload['custom_field4'] ?? null,
                'customer_group_id' => $this->resolveCustomerGroupId($businessId, $payload['customer_group_name'] ?? null),
            ];

            if ($contactCode !== '') {
                $data['contact_id'] = $contactCode;
            }

            if (trim((string) ($data['name'] ?? '')) === '' && trim((string) ($data['supplier_business_name'] ?? '')) === '') {
                $data['name'] = $contactCode !== '' ? $contactCode : ($mobile !== '' && $mobile !== '0' ? $mobile : $email);
            }

            DB::beginTransaction();

            if ($contact) {
                foreach ($data as $key => $value) {
                    $contact->$key = $value;
                }
                $contact->save();
                $message = 'Customer updated on peer.';
            } else {
                if (empty($data['contact_id'])) {
                    // Keep local contact_id unique if peer sent blank
                    $data['contact_id'] = 'CS'.time().rand(100, 999);
                }
                $data['business_id'] = $businessId;
                $data['created_by'] = $this->resolveCreatedBy($businessId);
                $contact = Contact::create($data);
                $message = 'Customer created on peer.';
            }

            DB::commit();

            cache()->forget('cross_store_customer_match_status');

            return [
                'success' => true,
                'message' => $message,
                'contact_id' => $contact->id,
                'contact_code' => $contact->contact_id,
            ];
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Cross-store receiveCustomer failed: '.$e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return ['success' => false, 'message' => $e->getMessage()];
        } finally {
            self::$receiving = false;
        }
    }

    protected function findSyncedContact(int $businessId, string $contactCode, string $mobile, string $email): ?Contact
    {
        // Include soft-deleted so updates restore instead of creating duplicates (count mismatch).
        $found = null;
        if ($contactCode !== '') {
            $found = Contact::withTrashed()
                ->where('business_id', $businessId)
                ->whereIn('type', ['customer', 'both'])
                ->where('contact_id', $contactCode)
                ->orderByDesc('id')
                ->first();
        }

        $mobile = $this->normalizeCustomerMobile($mobile);
        if (! $found && $mobile !== '') {
            $found = Contact::withTrashed()
                ->where('business_id', $businessId)
                ->whereIn('type', ['customer', 'both'])
                ->where('mobile', $mobile)
                ->orderByDesc('id')
                ->first();
        }

        if (! $found && $email !== '') {
            $found = Contact::withTrashed()
                ->where('business_id', $businessId)
                ->whereIn('type', ['customer', 'both'])
                ->where('email', $email)
                ->orderByDesc('id')
                ->first();
        }

        if ($found && method_exists($found, 'trashed') && $found->trashed()) {
            $found->restore();
        }

        return $found;
    }

    protected function resolveCustomerGroupId(int $businessId, ?string $name): ?int
    {
        $name = trim((string) $name);
        if ($name === '') {
            return null;
        }

        $existing = CustomerGroup::where('business_id', $businessId)
            ->whereRaw('LOWER(name) = ?', [strtolower($name)])
            ->first();

        if ($existing) {
            return (int) $existing->id;
        }

        $created = CustomerGroup::create([
            'business_id' => $businessId,
            'name' => $name,
            'amount' => 0,
            'price_calculation_type' => 'percentage',
            'selling_price_group_id' => null,
            'created_by' => $this->resolveCreatedBy($businessId),
        ]);

        return (int) $created->id;
    }

    public function receiveProduct(array $payload): array
    {
        self::$receiving = true;

        try {
            $businessId = (int) config('cross_store_sync.business_id');
            $locationId = (int) config('cross_store_sync.location_id');
            $sku = trim((string) ($payload['sku'] ?? ''));

            if ($sku === '') {
                return ['success' => false, 'message' => 'SKU is required.'];
            }

            $existing = Product::where('business_id', $businessId)
                ->where('sku', $sku)
                ->first();

            if ($existing) {
                $existing->product_locations()->syncWithoutDetaching([$locationId]);

                return [
                    'success' => true,
                    'message' => 'Product already exists; sale price left unchanged.',
                    'product_id' => $existing->id,
                ];
            }

            DB::beginTransaction();

            $unitId = $this->resolveUnitId($businessId, $payload['unit'] ?? null);
            $brandId = $this->resolveBrandId($businessId, $payload['brand_name'] ?? null);
            $categoryId = $this->resolveCategoryId($businessId, $payload['category_name'] ?? null);
            $createdBy = $this->resolveCreatedBy($businessId);

            $product = Product::create([
                'name' => $payload['name'] ?? $sku,
                'business_id' => $businessId,
                'type' => $payload['type'] ?? 'single',
                'unit_id' => $unitId,
                'brand_id' => $brandId,
                'category_id' => $categoryId,
                'tax_type' => $payload['tax_type'] ?? 'exclusive',
                'barcode_type' => $payload['barcode_type'] ?? 'C128',
                'sku' => $sku,
                'enable_stock' => (int) ($payload['enable_stock'] ?? 1),
                'not_for_selling' => (int) ($payload['not_for_selling'] ?? 0),
                'alert_quantity' => $payload['alert_quantity'] ?? null,
                'weight' => $payload['weight'] ?? null,
                'product_description' => $payload['product_description'] ?? null,
                'created_by' => $createdBy,
            ]);

            $product->product_locations()->sync([$locationId]);

            $variations = $payload['variations'] ?? [];
            if (empty($variations)) {
                $variations = [[
                    'sub_sku' => $sku,
                    'name' => 'DUMMY',
                    'product_variation_name' => 'DUMMY',
                    'is_dummy' => 1,
                    'default_purchase_price' => 0,
                    'dpp_inc_tax' => 0,
                    'profit_percent' => 0,
                    'default_sell_price' => 0,
                    'sell_price_inc_tax' => 0,
                ]];
            }

            $grouped = [];
            foreach ($variations as $row) {
                $pvName = $row['product_variation_name'] ?? 'DUMMY';
                $grouped[$pvName][] = $row;
            }

            foreach ($grouped as $pvName => $rows) {
                $isDummy = (int) ($rows[0]['is_dummy'] ?? ($pvName === 'DUMMY' ? 1 : 0));
                $productVariation = ProductVariation::create([
                    'name' => $pvName,
                    'product_id' => $product->id,
                    'is_dummy' => $isDummy,
                ]);

                foreach ($rows as $row) {
                    $variation = $productVariation->variations()->create([
                        'name' => $row['name'] ?? $pvName,
                        'product_id' => $product->id,
                        'sub_sku' => $row['sub_sku'] ?? $sku,
                        'default_purchase_price' => $row['default_purchase_price'] ?? 0,
                        'dpp_inc_tax' => $row['dpp_inc_tax'] ?? 0,
                        'profit_percent' => $row['profit_percent'] ?? 0,
                        'default_sell_price' => $row['default_sell_price'] ?? 0,
                        'sell_price_inc_tax' => $row['sell_price_inc_tax'] ?? 0,
                    ]);

                    if (class_exists(SellingPriceGroup::class) && method_exists(SellingPriceGroup::class, 'ensureVariationInAllGroups')) {
                        SellingPriceGroup::ensureVariationInAllGroups($businessId, $variation);
                    }
                }
            }

            DB::commit();

            return [
                'success' => true,
                'message' => 'Product created on peer.',
                'product_id' => $product->id,
            ];
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Cross-store receiveProduct failed: '.$e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return ['success' => false, 'message' => $e->getMessage()];
        } finally {
            self::$receiving = false;
        }
    }

    public function receiveStock(array $payload): array
    {
        self::$receiving = true;

        try {
            $businessId = (int) config('cross_store_sync.business_id');
            $locationId = (int) config('cross_store_sync.location_id');
            $sku = trim((string) ($payload['sku'] ?? ''));
            $subSku = trim((string) ($payload['sub_sku'] ?? ''));
            $qtyDelta = (float) ($payload['qty_delta'] ?? 0);

            if ($sku === '' || $subSku === '' || $qtyDelta == 0.0) {
                return ['success' => false, 'message' => 'sku, sub_sku and non-zero qty_delta are required.'];
            }

            $product = Product::where('business_id', $businessId)
                ->where('sku', $sku)
                ->first();

            if (! $product) {
                return ['success' => false, 'message' => 'Product not found for SKU '.$sku];
            }

            $variation = Variation::where('product_id', $product->id)
                ->where('sub_sku', $subSku)
                ->first();

            if (! $variation) {
                return ['success' => false, 'message' => 'Variation not found for sub_sku '.$subSku];
            }

            if ((int) $product->enable_stock !== 1) {
                return ['success' => true, 'message' => 'Stock disabled; ignored.'];
            }

            $details = VariationLocationDetails::where('variation_id', $variation->id)
                ->where('product_id', $product->id)
                ->where('location_id', $locationId)
                ->first();

            if (empty($details)) {
                $details = VariationLocationDetails::create([
                    'product_id' => $product->id,
                    'product_variation_id' => $variation->product_variation_id,
                    'variation_id' => $variation->id,
                    'location_id' => $locationId,
                    'qty_available' => 0,
                ]);
            }

            $details->qty_available = (float) $details->qty_available + $qtyDelta;
            $details->save();

            $this->logStockChange([
                'business_id' => $businessId,
                'product_id' => $product->id,
                'variation_id' => $variation->id,
                'sku' => $sku,
                'sub_sku' => $subSku,
                'qty_delta' => $qtyDelta,
                'qty_after' => (float) $details->qty_available,
                'source_site' => trim((string) ($payload['source_site'] ?? 'Peer store')) ?: 'Peer store',
                'event' => 'delta',
            ]);

            return [
                'success' => true,
                'message' => 'Stock updated.',
                'qty_available' => $details->qty_available,
            ];
        } catch (\Throwable $e) {
            Log::error('Cross-store receiveStock failed: '.$e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return ['success' => false, 'message' => $e->getMessage()];
        } finally {
            self::$receiving = false;
        }
    }

    /**
     * Local stock map keyed by "sku|sub_sku".
     */
    public function localStockMap(): array
    {
        $businessId = (int) config('cross_store_sync.business_id');
        $locationId = (int) config('cross_store_sync.location_id');

        $rows = DB::table('products as p')
            ->join('variations as v', function ($join) {
                $join->on('v.product_id', '=', 'p.id')->whereNull('v.deleted_at');
            })
            ->leftJoin('variation_location_details as vld', function ($join) use ($locationId) {
                $join->on('vld.variation_id', '=', 'v.id')
                    ->where('vld.location_id', '=', $locationId);
            })
            ->where('p.business_id', $businessId)
            ->whereNull('p.deleted_at')
            ->where('p.enable_stock', 1)
            ->whereRaw("TRIM(p.sku) <> ''")
            ->select([
                'p.sku',
                'v.sub_sku',
                DB::raw('COALESCE(vld.qty_available, 0) as qty'),
            ])
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $map[$row->sku.'|'.$row->sub_sku] = [
                'sku' => $row->sku,
                'sub_sku' => $row->sub_sku,
                'qty' => round((float) $row->qty, 4),
            ];
        }

        return $map;
    }

    public function receiveStockAbsolute(array $payload): array
    {
        self::$receiving = true;

        try {
            $businessId = (int) config('cross_store_sync.business_id');
            $locationId = (int) config('cross_store_sync.location_id');
            $sku = trim((string) ($payload['sku'] ?? ''));
            $subSku = trim((string) ($payload['sub_sku'] ?? ''));

            if ($sku === '' || $subSku === '' || ! array_key_exists('qty', $payload)) {
                return ['success' => false, 'message' => 'sku, sub_sku and qty are required.'];
            }

            $qty = round((float) $payload['qty'], 4);

            $product = Product::where('business_id', $businessId)->where('sku', $sku)->first();
            if (! $product) {
                return ['success' => false, 'message' => 'Product not found for SKU '.$sku];
            }

            $variation = Variation::where('product_id', $product->id)->where('sub_sku', $subSku)->first();
            if (! $variation) {
                return ['success' => false, 'message' => 'Variation not found for sub_sku '.$subSku];
            }

            $details = VariationLocationDetails::firstOrCreate(
                [
                    'variation_id' => $variation->id,
                    'product_id' => $product->id,
                    'location_id' => $locationId,
                ],
                [
                    'product_variation_id' => $variation->product_variation_id,
                    'qty_available' => 0,
                ]
            );

            $before = (float) $details->qty_available;
            $delta = round($qty - $before, 4);
            $details->qty_available = $qty;
            $details->save();

            if ($delta != 0.0) {
                $this->logStockChange([
                    'business_id' => $businessId,
                    'product_id' => $product->id,
                    'variation_id' => $variation->id,
                    'sku' => $sku,
                    'sub_sku' => $subSku,
                    'qty_delta' => $delta,
                    'qty_after' => $qty,
                    'source_site' => trim((string) ($payload['source_site'] ?? 'Peer store')) ?: 'Peer store',
                    'event' => 'absolute',
                ]);
            }

            return ['success' => true, 'message' => 'Absolute stock set.', 'qty_available' => $qty];
        } catch (\Throwable $e) {
            Log::error('Cross-store receiveStockAbsolute failed: '.$e->getMessage());

            return ['success' => false, 'message' => $e->getMessage()];
        } finally {
            self::$receiving = false;
        }
    }

    /**
     * Rows for product stock history UI (where stock change came from).
     */
    public function historyRowsForVariation(int $variationId): array
    {
        $logs = CrossStoreStockLog::where('variation_id', $variationId)
            ->orderBy('created_at', 'desc')
            ->limit(500)
            ->get();

        $rows = [];
        foreach ($logs as $log) {
            $rows[] = [
                'date' => $log->created_at?->toDateTimeString(),
                'transaction_id' => null,
                'contact_name' => $log->source_site,
                'supplier_business_name' => null,
                'quantity_change' => (float) $log->qty_delta,
                'stock' => $log->qty_after,
                'type' => 'cross_store_sync',
                'type_label' => 'Stock sync (from '.$log->source_site.')',
                'ref_no' => $log->event === 'absolute' ? 'match' : 'sync',
                'stock_in_second_unit' => 0,
            ];
        }

        return $rows;
    }

    protected function logStockChange(array $data): void
    {
        try {
            CrossStoreStockLog::create($data);
        } catch (\Throwable $e) {
            Log::warning('Cross-store stock log failed: '.$e->getMessage());
        }
    }

    public function receiveStockAbsoluteBatch(array $items): array
    {
        $fixed = 0;
        $failed = 0;
        foreach ($items as $item) {
            $result = $this->receiveStockAbsolute(is_array($item) ? $item : []);
            if ($result['success'] ?? false) {
                $fixed++;
            } else {
                $failed++;
            }
        }

        return [
            'success' => $failed === 0,
            'message' => "Absolute batch done. fixed={$fixed}, failed={$failed}",
            'fixed' => $fixed,
            'failed' => $failed,
        ];
    }

    /**
     * Local customer identity map for peer comparison.
     * Keys: c:{contact_id}, m:{mobile}, e:{email}
     */
    public function localCustomerMap(): array
    {
        $map = [];
        foreach ($this->localCustomerRecords() as $row) {
            foreach ($row['keys'] as $key) {
                // Prefer contact_id keys; do not let placeholder mobiles overwrite identities.
                if (isset($map[$key]) && str_starts_with($key, 'm:')) {
                    continue;
                }
                $map[$key] = [
                    'id' => $row['id'],
                    'contact_id' => $row['contact_id'],
                    'name' => $row['name'],
                    'mobile' => $row['mobile'],
                    'email' => $row['email'],
                ];
            }
        }

        return $map;
    }

    /**
     * @return array<int, string>
     */
    protected function customerIdentityKeys(?string $contactCode, ?string $mobile, ?string $email): array
    {
        $keys = [];
        $contactCode = trim((string) $contactCode);
        $mobile = $this->normalizeCustomerMobile($mobile);
        $email = strtolower(trim((string) $email));

        if ($contactCode !== '') {
            $keys[] = 'c:'.strtolower($contactCode);
        }
        if ($mobile !== '') {
            $keys[] = 'm:'.$mobile;
        }
        if ($email !== '' && ! in_array($email, ['n/a', 'na', 'none', 'null', '-'], true)) {
            $keys[] = 'e:'.$email;
        }

        return array_values(array_unique($keys));
    }

    /**
     * Treat placeholder mobiles (N/A, 0, none) as empty so they do not collide in sync maps.
     */
    protected function normalizeCustomerMobile(?string $mobile): string
    {
        $mobile = trim((string) $mobile);
        if ($mobile === '') {
            return '';
        }

        $lower = strtolower($mobile);
        if (in_array($lower, ['0', 'n/a', 'na', 'none', 'null', '-', 'nil'], true)) {
            return '';
        }

        return $mobile;
    }

    /**
     * Unique local customers with identity keys (avoids mobile placeholder collisions).
     *
     * @return array<int, array{id:int,contact_id:string,name:string,mobile:string,email:string,keys:array<int,string>}>
     */
    protected function localCustomerRecords(): array
    {
        $businessId = (int) config('cross_store_sync.business_id');

        $rows = Contact::where('business_id', $businessId)
            ->whereIn('type', ['customer', 'both'])
            ->where(function ($q) {
                $q->whereNull('contact_status')->orWhere('contact_status', 'active');
            })
            ->get([
                'id',
                'contact_id',
                'name',
                'mobile',
                'email',
            ]);

        $records = [];
        foreach ($rows as $row) {
            $keys = $this->customerIdentityKeys($row->contact_id, $row->mobile, $row->email);
            if (empty($keys)) {
                continue;
            }
            $records[(int) $row->id] = [
                'id' => (int) $row->id,
                'contact_id' => trim((string) $row->contact_id),
                'name' => (string) $row->name,
                'mobile' => $this->normalizeCustomerMobile($row->mobile),
                'email' => trim((string) ($row->email ?? '')),
                'keys' => $keys,
            ];
        }

        return $records;
    }

    /**
     * Navbar customer sync status vs peer (both directions).
     */
    public function customerMatchStatus(bool $fresh = false): array
    {
        if (! $this->enabled()) {
            return [
                'success' => false,
                'enabled' => false,
                'matched' => false,
                'missing' => 0,
                'missing_on_peer' => 0,
                'missing_local' => 0,
                'common' => 0,
                'local' => 0,
                'peer' => 0,
                'message' => 'Sync disabled',
            ];
        }

        $cacheKey = 'cross_store_customer_match_status';
        if (! $fresh && cache()->has($cacheKey)) {
            return cache()->get($cacheKey);
        }

        $localCodes = $this->localContactIdSet();
        $peerResponse = $this->requestPeer('GET', '/api/cross-store/customer-map');
        if (! $peerResponse || ! ($peerResponse['success'] ?? false)) {
            $status = [
                'success' => false,
                'enabled' => true,
                'matched' => false,
                'missing' => 0,
                'missing_on_peer' => 0,
                'missing_local' => 0,
                'common' => 0,
                'local' => count($localCodes),
                'peer' => 0,
                'message' => 'Peer unreachable',
            ];
            cache()->put($cacheKey, $status, now()->addSeconds(30));

            return $status;
        }

        $peerCodes = $this->peerContactIdSet($peerResponse['customers'] ?? []);
        $missingOnPeer = count(array_diff_key($localCodes, $peerCodes));
        $missingLocal = count(array_diff_key($peerCodes, $localCodes));
        $common = count(array_intersect_key($localCodes, $peerCodes));
        $missing = $missingOnPeer + $missingLocal;

        $status = [
            'success' => true,
            'enabled' => true,
            'matched' => $missing === 0,
            'missing' => $missing,
            'missing_on_peer' => $missingOnPeer,
            'missing_local' => $missingLocal,
            'common' => $common,
            'local' => count($localCodes),
            'peer' => count($peerCodes),
            'message' => $missing === 0
                ? 'All customers synced'
                : trim(
                    ($missingOnPeer > 0 ? $missingOnPeer.' missing on peer' : '')
                    .($missingOnPeer > 0 && $missingLocal > 0 ? ', ' : '')
                    .($missingLocal > 0 ? $missingLocal.' missing local' : '')
                ),
        ];
        cache()->put($cacheKey, $status, now()->addSeconds(45));

        return $status;
    }

    /**
     * Make both stores equal: assign missing contact_ids, push local gaps, pull peer gaps.
     */
    public function reconcileCustomers(): array
    {
        if (! $this->enabled()) {
            return ['success' => false, 'message' => 'Cross-store sync is disabled.', 'fixed' => 0];
        }

        $assigned = $this->ensureAllCustomersHaveContactId();

        $peerResponse = $this->requestPeer('GET', '/api/cross-store/customer-map');
        if (! $peerResponse || ! ($peerResponse['success'] ?? false)) {
            return ['success' => false, 'message' => 'Peer unreachable.', 'fixed' => 0];
        }

        $peerCodes = $this->peerContactIdSet($peerResponse['customers'] ?? []);
        $localByCode = $this->localCustomersByContactId();

        $pushed = 0;
        foreach ($localByCode as $code => $row) {
            if (! isset($peerCodes[$code])) {
                $this->pushCustomer((int) $row['id']);
                $pushed++;
            }
        }

        // Refresh peer map after push, then pull peer-only customers locally.
        $peerResponse2 = $this->requestPeer('GET', '/api/cross-store/customer-map');
        $peerRows = $this->uniquePeerCustomers(($peerResponse2['customers'] ?? null) ?: ($peerResponse['customers'] ?? []));
        $localCodes = $this->localContactIdSet();
        $pulled = 0;

        foreach ($peerRows as $row) {
            $code = strtolower(trim((string) ($row['contact_id'] ?? '')));
            if ($code === '' || isset($localCodes[$code])) {
                continue;
            }

            $result = $this->receiveCustomer([
                'contact_id' => $row['contact_id'] ?? '',
                'type' => 'customer',
                'name' => $row['name'] ?? ($row['contact_id'] ?? 'Customer'),
                'mobile' => $row['mobile'] ?? '',
                'email' => $row['email'] ?? '',
            ]);

            if ($result['success'] ?? false) {
                $pulled++;
                $localCodes[$code] = true;
            }
        }

        cache()->forget('cross_store_customer_match_status');

        $fixed = $assigned + $pushed + $pulled;
        $parts = [];
        if ($assigned > 0) {
            $parts[] = "fixed {$assigned} contact_id";
        }
        if ($pushed > 0) {
            $parts[] = "pushed {$pushed}";
        }
        if ($pulled > 0) {
            $parts[] = "pulled {$pulled}";
        }

        return [
            'success' => true,
            'message' => $fixed === 0 ? 'Already equal on both stores.' : ('Customers matched: '.implode(', ', $parts)),
            'fixed' => $fixed,
            'assigned' => $assigned,
            'pushed' => $pushed,
            'pulled' => $pulled,
        ];
    }

    /**
     * @return array<string, true>
     */
    protected function localContactIdSet(): array
    {
        $set = [];
        foreach ($this->localCustomersByContactId() as $code => $row) {
            $set[$code] = true;
        }

        return $set;
    }

    /**
     * @return array<string, array{id:int,contact_id:string,name:string,mobile:string,email:string}>
     */
    protected function localCustomersByContactId(): array
    {
        $businessId = (int) config('cross_store_sync.business_id');
        $rows = Contact::where('business_id', $businessId)
            ->whereIn('type', ['customer', 'both'])
            ->where(function ($q) {
                $q->whereNull('contact_status')->orWhere('contact_status', 'active');
            })
            ->whereNotNull('contact_id')
            ->where('contact_id', '<>', '')
            ->orderBy('id')
            ->get(['id', 'contact_id', 'name', 'mobile', 'email']);

        $map = [];
        foreach ($rows as $row) {
            $code = strtolower(trim((string) $row->contact_id));
            if ($code === '' || isset($map[$code])) {
                continue;
            }
            $map[$code] = [
                'id' => (int) $row->id,
                'contact_id' => trim((string) $row->contact_id),
                'name' => (string) $row->name,
                'mobile' => $this->normalizeCustomerMobile($row->mobile),
                'email' => trim((string) ($row->email ?? '')),
            ];
        }

        return $map;
    }

    /**
     * @param  array<string, array<string, mixed>>  $peerMap
     * @return array<string, true>
     */
    protected function peerContactIdSet(array $peerMap): array
    {
        $set = [];
        foreach ($this->uniquePeerCustomers($peerMap) as $row) {
            $code = strtolower(trim((string) ($row['contact_id'] ?? '')));
            if ($code !== '') {
                $set[$code] = true;
            }
        }

        return $set;
    }

    /**
     * Assign contact_id to blanks + make duplicate contact_ids unique.
     */
    protected function ensureAllCustomersHaveContactId(): int
    {
        $businessId = (int) config('cross_store_sync.business_id');
        $fixed = 0;

        $blank = Contact::where('business_id', $businessId)
            ->whereIn('type', ['customer', 'both'])
            ->where(function ($q) {
                $q->whereNull('contact_status')->orWhere('contact_status', 'active');
            })
            ->where(function ($q) {
                $q->whereNull('contact_id')->orWhere('contact_id', '');
            })
            ->get();

        foreach ($blank as $row) {
            $row->contact_id = $this->nextUniqueContactCode($businessId, (int) $row->id);
            if ($row->mobile === null) {
                $row->mobile = '';
            }
            $row->save();
            $fixed++;
        }

        // Keep lowest id for each contact_id; re-code newer duplicates.
        $dupCodes = Contact::where('business_id', $businessId)
            ->whereIn('type', ['customer', 'both'])
            ->where(function ($q) {
                $q->whereNull('contact_status')->orWhere('contact_status', 'active');
            })
            ->whereNotNull('contact_id')
            ->where('contact_id', '<>', '')
            ->select('contact_id')
            ->groupBy('contact_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('contact_id');

        foreach ($dupCodes as $code) {
            $rows = Contact::where('business_id', $businessId)
                ->whereIn('type', ['customer', 'both'])
                ->where(function ($q) {
                    $q->whereNull('contact_status')->orWhere('contact_status', 'active');
                })
                ->where('contact_id', $code)
                ->orderBy('id')
                ->get();

            foreach ($rows as $i => $row) {
                if ($i === 0) {
                    continue; // keep original code on oldest
                }
                $row->contact_id = $this->nextUniqueContactCode($businessId, (int) $row->id);
                $row->save();
                $fixed++;
            }
        }

        return $fixed;
    }

    protected function nextUniqueContactCode(int $businessId, int $fallbackId): string
    {
        for ($i = 0; $i < 30; $i++) {
            $ref = $this->setAndGetContactReferenceCount($businessId);
            $code = $this->generateContactReference($businessId, $ref, $fallbackId);
            $exists = Contact::where('business_id', $businessId)
                ->where('contact_id', $code)
                ->exists();
            if (! $exists) {
                return $code;
            }
        }

        return 'CS'.$fallbackId.'_'.time();
    }

    protected function setAndGetContactReferenceCount(int $businessId): int
    {
        // Reuse ProductUtil/Util reference counter via app container when available.
        try {
            return (int) app(\App\Utils\Util::class)->setAndGetReferenceCount('contacts', $businessId);
        } catch (\Throwable $e) {
            return (int) Contact::where('business_id', $businessId)->count() + 1;
        }
    }

    protected function generateContactReference(int $businessId, int $refCount, int $fallbackId): string
    {
        try {
            $code = (string) app(\App\Utils\Util::class)->generateReferenceNumber('contacts', $refCount, $businessId);
            if ($code !== '') {
                return $code;
            }
        } catch (\Throwable $e) {
            // fall through
        }

        return 'CS'.$fallbackId;
    }

    /**
     * @param  array<int, string>  $keys
     * @param  array<string, mixed>  $map
     */
    protected function customerKeysExistInMap(array $keys, array $map): bool
    {
        foreach ($keys as $key) {
            if (isset($map[$key])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Dedupe peer customer-map rows into unique customers.
     *
     * @param  array<string, array<string, mixed>>  $peerMap
     * @return array<string, array<string, mixed>>
     */
    protected function uniquePeerCustomers(array $peerMap): array
    {
        $unique = [];
        foreach ($peerMap as $row) {
            if (! is_array($row)) {
                continue;
            }
            $code = trim((string) ($row['contact_id'] ?? ''));
            $mobile = $this->normalizeCustomerMobile($row['mobile'] ?? '');
            $email = strtolower(trim((string) ($row['email'] ?? '')));

            if ($code !== '') {
                $uid = 'c:'.strtolower($code);
            } elseif ($mobile !== '') {
                $uid = 'm:'.$mobile;
            } elseif ($email !== '' && ! in_array($email, ['n/a', 'na', 'none', 'null', '-'], true)) {
                $uid = 'e:'.$email;
            } else {
                continue;
            }

            if (! isset($unique[$uid])) {
                $unique[$uid] = $row;
            }
        }

        return $unique;
    }

    /**
     * Lightweight match status for navbar (cached briefly).
     */
    public function stockMatchStatus(bool $fresh = false): array
    {
        if (! $this->enabled()) {
            return [
                'success' => false,
                'enabled' => false,
                'matched' => false,
                'mismatches' => 0,
                'common' => 0,
                'message' => 'Sync disabled',
            ];
        }

        $cacheKey = 'cross_store_stock_match_status';
        if (! $fresh && cache()->has($cacheKey)) {
            return cache()->get($cacheKey);
        }

        $local = $this->localStockMap();
        $peerResponse = $this->requestPeer('GET', '/api/cross-store/stock-map');
        if (! $peerResponse || ! ($peerResponse['success'] ?? false)) {
            $status = [
                'success' => false,
                'enabled' => true,
                'matched' => false,
                'mismatches' => 0,
                'common' => 0,
                'message' => 'Peer unreachable',
            ];
            cache()->put($cacheKey, $status, now()->addSeconds(30));

            return $status;
        }

        $peer = $peerResponse['stocks'] ?? [];
        $common = 0;
        $mismatches = 0;
        foreach ($local as $key => $row) {
            if (! isset($peer[$key])) {
                continue;
            }
            $common++;
            if (abs($row['qty'] - (float) $peer[$key]) > 0.0001) {
                $mismatches++;
            }
        }

        $status = [
            'success' => true,
            'enabled' => true,
            'matched' => $mismatches === 0,
            'mismatches' => $mismatches,
            'common' => $common,
            'message' => $mismatches === 0
                ? 'All stock matched'
                : $mismatches.' stock mismatch',
        ];
        cache()->put($cacheKey, $status, now()->addSeconds(45));

        return $status;
    }

    /**
     * Match mismatched stock with peer.
     * Master pushes its qty to peer. Child pulls master qty onto itself.
     */
    public function reconcileStock(): array
    {
        if (! $this->enabled()) {
            return ['success' => false, 'message' => 'Cross-store sync is disabled.', 'fixed' => 0];
        }

        if (! config('cross_store_sync.reconcile_enabled', true)) {
            return ['success' => false, 'message' => 'Reconcile is disabled.', 'fixed' => 0];
        }

        $local = $this->localStockMap();
        $peerResponse = $this->requestPeer('GET', '/api/cross-store/stock-map');
        if (! $peerResponse || ! ($peerResponse['success'] ?? false)) {
            return [
                'success' => false,
                'message' => 'Could not fetch peer stock map.',
                'fixed' => 0,
                'peer' => $peerResponse,
            ];
        }

        $peer = $peerResponse['stocks'] ?? [];
        $isMaster = (bool) config('cross_store_sync.is_master');
        $mismatches = [];

        if ($isMaster) {
            foreach ($local as $key => $row) {
                if (! isset($peer[$key])) {
                    continue;
                }
                if (abs($row['qty'] - (float) $peer[$key]) > 0.0001) {
                    $mismatches[] = [
                        'sku' => $row['sku'],
                        'sub_sku' => $row['sub_sku'],
                        'qty' => $row['qty'],
                    ];
                }
            }

            if (empty($mismatches)) {
                cache()->forget('cross_store_stock_match_status');

                return ['success' => true, 'message' => 'Already matched.', 'fixed' => 0];
            }

            $result = $this->requestPeer('POST', '/api/cross-store/stock-absolute-batch', [
                'source_site' => (string) config('cross_store_sync.site_name', config('app.name')),
                'items' => $mismatches,
            ]);
            cache()->forget('cross_store_stock_match_status');

            return [
                'success' => (bool) ($result['success'] ?? false),
                'message' => $result['message'] ?? 'Reconcile pushed to peer.',
                'fixed' => count($mismatches),
                'direction' => 'master_to_peer',
            ];
        }

        // Child: adopt master (peer) qty for mismatches
        $peerSite = (string) config('cross_store_sync.peer_site_name', 'Peer store');
        foreach ($peer as $key => $peerQty) {
            if (! isset($local[$key])) {
                continue;
            }
            if (abs($local[$key]['qty'] - (float) $peerQty) > 0.0001) {
                [$sku, $subSku] = explode('|', $key, 2);
                $mismatches[] = [
                    'sku' => $sku,
                    'sub_sku' => $subSku,
                    'qty' => round((float) $peerQty, 4),
                    'source_site' => $peerSite,
                ];
            }
        }

        if (empty($mismatches)) {
            cache()->forget('cross_store_stock_match_status');

            return ['success' => true, 'message' => 'Already matched.', 'fixed' => 0];
        }

        $result = $this->receiveStockAbsoluteBatch($mismatches);
        cache()->forget('cross_store_stock_match_status');

        return [
            'success' => (bool) ($result['success'] ?? false),
            'message' => $result['message'] ?? 'Reconcile pulled from master.',
            'fixed' => (int) ($result['fixed'] ?? count($mismatches)),
            'direction' => 'peer_to_local',
        ];
    }

    protected function requestPeer(string $method, string $path, array $payload = []): ?array
    {
        try {
            $url = config('cross_store_sync.peer_url').$path;
            $pending = Http::timeout(max(30, (int) config('cross_store_sync.timeout', 8)))
                ->withHeaders([
                    'X-Cross-Store-Token' => config('cross_store_sync.token'),
                    'Accept' => 'application/json',
                ])
                ->asJson();

            if (config('app.env') !== 'production') {
                $pending = $pending->withoutVerifying();
            }

            $response = strtoupper($method) === 'GET'
                ? $pending->get($url)
                : $pending->post($url, $payload);

            return $response->json();
        } catch (\Throwable $e) {
            Log::warning('Cross-store peer request failed: '.$e->getMessage(), [
                'path' => $path,
            ]);

            return null;
        }
    }

    protected function postToPeer(string $path, array $payload): void
    {
        $response = $this->requestPeer('POST', $path, $payload);
        if ($response === null) {
            return;
        }
        if (! ($response['success'] ?? true)) {
            Log::warning('Cross-store sync peer error', [
                'path' => $path,
                'body' => $response,
            ]);
        }
    }

    protected function resolveUnitId(int $businessId, ?array $unit): int
    {
        $actual = trim((string) ($unit['actual_name'] ?? 'Pieces'));
        $short = trim((string) ($unit['short_name'] ?? 'Pc'));

        $existing = Unit::where('business_id', $businessId)
            ->whereRaw('LOWER(actual_name) = ?', [strtolower($actual)])
            ->first();

        if ($existing) {
            return (int) $existing->id;
        }

        $created = Unit::create([
            'business_id' => $businessId,
            'actual_name' => $actual !== '' ? $actual : 'Pieces',
            'short_name' => $short !== '' ? $short : 'Pc',
            'allow_decimal' => (int) ($unit['allow_decimal'] ?? 0),
            'created_by' => $this->resolveCreatedBy($businessId),
        ]);

        return (int) $created->id;
    }

    protected function resolveBrandId(int $businessId, ?string $name): ?int
    {
        $name = trim((string) $name);
        if ($name === '') {
            return null;
        }

        $existing = Brands::where('business_id', $businessId)
            ->whereRaw('LOWER(name) = ?', [strtolower($name)])
            ->first();

        if ($existing) {
            return (int) $existing->id;
        }

        $created = Brands::create([
            'business_id' => $businessId,
            'name' => $name,
            'created_by' => $this->resolveCreatedBy($businessId),
        ]);

        return (int) $created->id;
    }

    protected function resolveCategoryId(int $businessId, ?string $name): ?int
    {
        $name = trim((string) $name);
        if ($name === '') {
            return null;
        }

        $existing = Category::where('business_id', $businessId)
            ->whereRaw('LOWER(name) = ?', [strtolower($name)])
            ->where(function ($q) {
                $q->whereNull('category_type')->orWhere('category_type', 'product');
            })
            ->first();

        if ($existing) {
            return (int) $existing->id;
        }

        $created = Category::create([
            'name' => $name,
            'business_id' => $businessId,
            'short_code' => null,
            'parent_id' => 0,
            'created_by' => $this->resolveCreatedBy($businessId),
            'category_type' => 'product',
        ]);

        return (int) $created->id;
    }

    protected function resolveCreatedBy(int $businessId): int
    {
        $userId = User::where('business_id', $businessId)->value('id');

        return (int) ($userId ?: 1);
    }
}
