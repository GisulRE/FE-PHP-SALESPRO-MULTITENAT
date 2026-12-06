<?php

namespace App\Services;

use App\Product;
use App\Product_Warehouse;
use App\ProductPurchase;
use App\PosSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class ProductCostService
{
    public static function getCostMethod(): int
    {
        try {
            $setting = PosSetting::latest()->first();
            return $setting && isset($setting->cost_method) ? (int)$setting->cost_method : 0;
        } catch (\Throwable $th) {
            return 0;
        }
    }

    public static function getDefaultAverageDays(): int
    {
        try {
            $setting = PosSetting::latest()->first();
            return $setting && !empty($setting->cost_average_days) ? (int)$setting->cost_average_days : 30;
        } catch (\Throwable $th) {
            return 30;
        }
    }

    public static function calculateWeightedAverageCost(int $productId, $warehouseId = null, $startDate = null, $endDate = null): ?float
    {
        $query = DB::table('product_purchases as pp')
            ->join('purchases as p', 'p.id', '=', 'pp.purchase_id')
            ->where('pp.product_id', $productId)
            ->where('pp.status', true);

        if (auth()->check() && auth()->user()->company_id && Schema::hasColumn('purchases', 'company_id')) {
            $query->where('p.company_id', auth()->user()->company_id);
        }

        if (!empty($warehouseId) && $warehouseId !== 'all') {
            $query->where('p.warehouse_id', $warehouseId);
        }

        if (!empty($startDate)) {
            $query->whereDate('p.created_at', '>=', $startDate);
        }

        if (!empty($endDate)) {
            $query->whereDate('p.created_at', '<=', $endDate);
        }

        $res = $query->selectRaw('SUM(pp.recieved * pp.net_unit_cost) as total_val, SUM(pp.recieved) as total_qty')->first();

        if ($res && $res->total_qty > 0) {
            return round((float)($res->total_val / $res->total_qty), 4);
        }

        // Fallback a compras históricas si no hay en la ventana temporal
        if (!empty($startDate) || !empty($endDate)) {
            $fb = DB::table('product_purchases as pp')
                ->join('purchases as p', 'p.id', '=', 'pp.purchase_id')
                ->where('pp.product_id', $productId)
                ->where('pp.status', true);

            if (auth()->check() && auth()->user()->company_id && Schema::hasColumn('purchases', 'company_id')) {
                $fb->where('p.company_id', auth()->user()->company_id);
            }

            if (!empty($warehouseId) && $warehouseId !== 'all') {
                $fb->where('p.warehouse_id', $warehouseId);
            }

            $resFb = $fb->selectRaw('SUM(pp.recieved * pp.net_unit_cost) as total_val, SUM(pp.recieved) as total_qty')->first();

            if ($resFb && $resFb->total_qty > 0) {
                return round((float)($resFb->total_val / $resFb->total_qty), 4);
            }
        }

        return null;
    }

    public static function updateProductCostOnPurchase(int $productId, int $warehouseId, float $netUnitCost): float
    {
        $costMethod = self::getCostMethod();

        if ($costMethod === 1) {
            $days = self::getDefaultAverageDays();
            $startDate = $days > 0 ? date('Y-m-d', strtotime("-{$days} days")) : null;
            $endDate = date('Y-m-d');

            $whCost = self::calculateWeightedAverageCost($productId, $warehouseId, $startDate, $endDate) ?? round($netUnitCost, 4);

            $pw = Product_Warehouse::firstOrNew(['product_id' => $productId, 'warehouse_id' => $warehouseId]);
            if (auth()->check() && auth()->user()->company_id && Schema::hasColumn('product_warehouse', 'company_id')) {
                $pw->company_id = auth()->user()->company_id;
            }
            $pw->cost = $whCost;
            $pw->save();

            $globalCost = self::calculateWeightedAverageCost($productId, null, $startDate, $endDate) ?? $whCost;
            Product::where('id', $productId)->update(['cost' => $globalCost]);

            return $whCost;
        } else {
            $cost = round($netUnitCost, 4);
            Product::where('id', $productId)->update(['cost' => $cost]);

            $pw = Product_Warehouse::firstOrNew(['product_id' => $productId, 'warehouse_id' => $warehouseId]);
            if (auth()->check() && auth()->user()->company_id && Schema::hasColumn('product_warehouse', 'company_id')) {
                $pw->company_id = auth()->user()->company_id;
            }
            $pw->cost = $cost;
            $pw->save();

            return $cost;
        }
    }

    public static function recalculateBulkCosts($warehouseId = null, $startDate = null, $endDate = null): array
    {
        $query = DB::table('product_purchases as pp')
            ->join('purchases as p', 'p.id', '=', 'pp.purchase_id')
            ->where('pp.status', true);

        if (auth()->check() && auth()->user()->company_id && Schema::hasColumn('purchases', 'company_id')) {
            $query->where('p.company_id', auth()->user()->company_id);
        }

        if (!empty($warehouseId) && $warehouseId !== 'all') {
            $query->where('p.warehouse_id', $warehouseId);
        }

        if (!empty($startDate)) {
            $query->whereDate('p.created_at', '>=', $startDate);
        }

        if (!empty($endDate)) {
            $query->whereDate('p.created_at', '<=', $endDate);
        }

        $records = $query->select(
            'pp.product_id',
            'p.warehouse_id',
            DB::raw('SUM(pp.recieved * pp.net_unit_cost) as total_val'),
            DB::raw('SUM(pp.recieved) as total_qty')
        )->groupBy('pp.product_id', 'p.warehouse_id')->get();

        $updatedCount = 0;
        $productTotals = [];

        foreach ($records as $row) {
            if ($row->total_qty > 0) {
                $cost = round((float)($row->total_val / $row->total_qty), 4);
                $pw = Product_Warehouse::firstOrNew(['product_id' => $row->product_id, 'warehouse_id' => $row->warehouse_id]);
                if (auth()->check() && auth()->user()->company_id && Schema::hasColumn('product_warehouse', 'company_id')) {
                    $pw->company_id = auth()->user()->company_id;
                }
                $pw->cost = $cost;
                $pw->save();

                if (!isset($productTotals[$row->product_id])) {
                    $productTotals[$row->product_id] = ['val' => 0, 'qty' => 0];
                }
                $productTotals[$row->product_id]['val'] += (float)$row->total_val;
                $productTotals[$row->product_id]['qty'] += (float)$row->total_qty;
                $updatedCount++;
            }
        }

        $updatedProducts = 0;
        foreach ($productTotals as $prodId => $totals) {
            if ($totals['qty'] > 0) {
                Product::where('id', $prodId)->update(['cost' => round((float)($totals['val'] / $totals['qty']), 4)]);
                $updatedProducts++;
            }
        }

        return [
            'success' => true,
            'updated_warehouse_records' => $updatedCount,
            'updated_products' => $updatedProducts
        ];
    }

    public static function getProductCost(int $productId, $warehouseId = null, $variantId = null): float
    {
        $costMethod = self::getCostMethod();

        if ($costMethod === 1) {
            if (!empty($warehouseId)) {
                $pw = Product_Warehouse::where('product_id', $productId)->where('warehouse_id', $warehouseId)->first();
                if ($pw && !is_null($pw->cost) && $pw->cost > 0) {
                    return (float)$pw->cost;
                }
            }

            $prod = Product::select('id', 'cost')->find($productId);
            if ($prod && !is_null($prod->cost) && $prod->cost > 0) {
                return (float)$prod->cost;
            }

            return self::calculateWeightedAverageCost($productId, $warehouseId) ?? 0;
        } else {
            // Lógica original de última compra
            if ($variantId) {
                $item = ProductPurchase::select('id', 'net_unit_cost')->where([['status', true], ['product_id', $productId], ['variant_id', $variantId]])->orderBy('id', 'desc')->first();
            } else {
                $item = ProductPurchase::select('id', 'net_unit_cost')->where([['status', true], ['product_id', $productId]])->orderBy('id', 'desc')->first();
            }

            if ($item) return (float)$item->net_unit_cost;

            $prod = Product::select('id', 'cost')->find($productId);
            return $prod ? (float)$prod->cost : 0;
        }
    }
}
