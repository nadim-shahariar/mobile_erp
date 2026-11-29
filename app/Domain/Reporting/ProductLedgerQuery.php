<?php

namespace App\Domain\Reporting;

use App\Enums\SaleStatus;
use App\Models\ProductVariant;
use App\Models\StockTransfer;
use App\Models\User;
use App\Support\BusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ProductLedgerQuery
{
    public function query(User $actor, array $filters)
    {
        $scope = $actor->accessibleUnitIds();
        if (($filters['unit'] ?? 'all') !== 'all') {
            $id = (int) $filters['unit'];
            abort_unless(in_array($id, $scope, true), 403);
            $scope = [$id];
        }
        $sold = DB::table('sale_items as item')->join('sales as sale', 'sale.id', '=', 'item.sale_id')->join('business_units as unit', 'unit.id', '=', 'sale.business_unit_id')
            ->leftJoin('inventory_cycles as sold_cycle', 'sold_cycle.id', '=', 'item.inventory_cycle_id')->whereIn('sale.business_unit_id', $scope)->where('sale.status', SaleStatus::Posted->value)
            ->selectRaw("'sale' as kind, item.id as row_id, sale.posted_at as date_at, unit.id as unit_id, unit.name as unit_name, item.description, item.identifier, item.line_type as product_type, 'SOLD' as status, item.quantity as qty, COALESCE(sold_cycle.acquisition_value,item.unit_cost) as buying_unit, item.cost_total, item.line_total as selling_total, item.sale_id, item.product_variant_id as variant_id");
        $owner = 'COALESCE(phone.current_unit_id, repair.business_unit_id, delivery.business_unit_id, transfer.from_unit_id, event.from_unit_id, event.to_unit_id, cycle.initial_unit_id)';
        $phones = DB::table('inventory_cycles as cycle')->join('serialized_units as phone', 'phone.id', '=', 'cycle.serialized_unit_id')
            ->join('product_variants as variant', 'variant.id', '=', 'phone.product_variant_id')->join('products as product', 'product.id', '=', 'variant.product_id')
            ->leftJoin('inventory_events as event', 'event.id', '=', 'phone.last_event_id')
            ->leftJoin('phone_repairs as repair', fn ($q) => $q->on('repair.serialized_unit_id', '=', 'phone.id')->where('repair.status', 'OUT'))
            ->leftJoin('external_deliveries as delivery', fn ($q) => $q->on('delivery.serialized_unit_id', '=', 'phone.id')->where('delivery.status', 'OUT'))
            ->leftJoin('stock_transfers as transfer', fn ($q) => $q->on('transfer.id', '=', 'event.reference_id')->where('event.reference_type', (new StockTransfer)->getMorphClass()))
            ->join('business_units as unit', fn ($q) => $q->on('unit.id', '=', DB::raw($owner)))
            ->whereNull('cycle.closed_at')->whereIn('unit.id', $scope)
            ->selectRaw("'phone' as kind, cycle.id as row_id, cycle.acquired_at as date_at, unit.id as unit_id, unit.name as unit_name, product.name as description, COALESCE(phone.primary_imei, phone.secondary_imei) as identifier, 'PHONE' as product_type, CASE WHEN phone.current_custody='AT_REPAIR_VENDOR' THEN 'IN_REPAIR' WHEN phone.current_custody='IN_UNIT' THEN 'IN_STOCK' ELSE phone.current_custody END as status, 1 as qty, cycle.acquisition_value as buying_unit, cycle.effective_cost_basis as cost_total, NULL as selling_total, NULL as sale_id, variant.id as variant_id");
        $accessories = DB::table('accessory_stock_balances as balance')->join('business_units as unit', 'unit.id', '=', 'balance.business_unit_id')->join('product_variants as variant', 'variant.id', '=', 'balance.product_variant_id')->join('products as product', 'product.id', '=', 'variant.product_id')
            ->whereIn('balance.business_unit_id', $scope)->where('balance.qty_on_hand', '>', 0)
            ->selectRaw("'accessory' as kind, balance.id as row_id, balance.created_at as date_at, unit.id as unit_id, unit.name as unit_name, product.name as description, variant.sku as identifier, 'ACCESSORY' as product_type, 'IN_STOCK' as status, balance.qty_on_hand as qty, balance.average_cost as buying_unit, (balance.average_cost * balance.qty_on_hand) as cost_total, NULL as selling_total, NULL as sale_id, variant.id as variant_id");
        $q = DB::query()->fromSub($sold->unionAll($phones)->unionAll($accessories), 'ledger');
        if (($filters['status'] ?? 'ALL') !== 'ALL') {
            $q->where('status', $filters['status']);
        }
        if (($filters['type'] ?? 'ALL') !== 'ALL') {
            $q->where('product_type', $filters['type']);
        }
        if (trim($filters['search'] ?? '') !== '') {
            $term = '%'.trim($filters['search']).'%';
            $variantIds = ProductVariant::where('sku', 'like', $term)->orWhere('color', 'like', $term)->orWhere('country', 'like', $term)->orWhere('storage', 'like', $term)->orWhereHas('product', fn ($p) => $p->where('name', 'like', $term)->orWhereHas('brand', fn ($b) => $b->where('name', 'like', $term)))->select('id');
            $q->where(fn ($s) => $s->where('description', 'like', $term)->orWhere('identifier', 'like', $term)->orWhereIn('variant_id', $variantIds));
        }
        if ($filters['from'] ?? null) {
            $q->where('date_at', '>=', CarbonImmutable::parse($filters['from'], BusinessClock::timezone())->startOfDay()->utc());
        }
        if ($filters['to'] ?? null) {
            $q->where('date_at', '<=', CarbonImmutable::parse($filters['to'], BusinessClock::timezone())->endOfDay()->utc());
        }

        return $q;
    }
}
