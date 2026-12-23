<?php

namespace App\Classes;

use App\Http\Resources\Api\General\GeneralResource;
use App\Http\Resources\Api\Stock\StockListResource;
use App\Models\Classification;
use App\Models\Manufacturer;
use App\Models\NewStockArrival;
use App\Models\OrderProduct;
use App\Models\Stock;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class HomePageApiParser
{

    /**
     * @param array $product
     * @return AnonymousResourceCollection
     */
    public static function parseProductType(array $product) : AnonymousResourceCollection|array
    {
        return match($product['type']){
            "classifications" => self::getProductByClassification($product['id'], $product['limit']),
            "productcategories" => self::getProductByProductCategories($product['id'], $product['limit']),
            "manufacturers" => self::getProductByManufacturer($product['id'], $product['limit']),
            "new_arrivals" => self::newArrivals($product['limit']),
            "topBrands" => self::topBrands(),
            "lowestClassifications" => self::lowestClassifications(),
            "lowestClassificationsRetail" => self::lowestClassificationsRetail(),
            "ImageSlider" => self::ImageSlider(),
            "specialOffers" => self::getSpecialOffers($product['limit']),
            "decemberPromo" => self::getDecemberPromo($product['limit'] ?? 15),
            "topSellingProduct" =>self::topSellingProduct($product['limit']),
            default => []
        };
    }


    /**
     * @param int $id
     * @param int $limit
     * @return \Illuminate\Http\Resources\Json\AnonymousResourceCollection
     */
    public static function getProductByClassification(int $id, int $limit =15) : AnonymousResourceCollection
    {
        return StockListResource::collection(
            Stock::query()->with([ApplicationEnvironment::$stock_model_string])->join(ApplicationEnvironment::$stock_model_string, ApplicationEnvironment::$stock_model_string.".stock_id", "=", "stocks.id" )
                ->where('stocks.classification_id', $id)
                ->orderBy(ApplicationEnvironment::$stock_model_string.".quantity", "DESC")
                ->limit($limit)
                ->select('stocks.*')
                ->get()
        );
    }


    /**
     * @param int $id
     * @param int $limit
     * @return AnonymousResourceCollection
     */
    public static function getProductByManufacturer(int $id, int $limit =15) : AnonymousResourceCollection
    {
        return StockListResource::collection(
            Stock::query()->with([ApplicationEnvironment::$stock_model_string])->join(ApplicationEnvironment::$stock_model_string, ApplicationEnvironment::$stock_model_string.".stock_id", "=", "stocks.id" )
                ->where('stocks.manufacturer_id', $id)
                ->orderBy(ApplicationEnvironment::$stock_model_string.".quantity", "DESC")
                ->limit($limit)
                ->select('stocks.*')
                ->get()
        );
    }


    /**
     * @param int $id
     * @param int $limit
     * @return AnonymousResourceCollection
     */
    public static function getProductByProductCategories(int $id, int $limit =15) : AnonymousResourceCollection
    {
        return StockListResource::collection(
            Stock::query()->with([ApplicationEnvironment::$stock_model_string])->join(ApplicationEnvironment::$stock_model_string, ApplicationEnvironment::$stock_model_string.".stock_id", "=", "stocks.id" )
                ->where('stocks.productcategory_id', $id)
                ->orderBy(ApplicationEnvironment::$stock_model_string.".quantity", "DESC")
                ->limit($limit)
                ->select('stocks.*')
                ->get()
        );
    }


    /**
     * @param int $id
     * @param int $limit
     * @return AnonymousResourceCollection
     */
    public static function getSpecialOffers($limit =15) : AnonymousResourceCollection
    {
        return StockListResource::collection(
            Stock::query()->whereHas(ApplicationEnvironment::$stock_model_string, function ($query) {
                $query->where('special_offer', 1);
            })->limit($limit)->get()
        );
    }

    public static function getDecemberPromo(int $limit = 15): AnonymousResourceCollection
    {
        $table = ApplicationEnvironment::$stock_model_string;
        $ids = array_values(array_unique(array_map('intval', DecemberPromoStocks::localIdsForCurrentApp())));

        if (empty($ids)) {
            return StockListResource::collection(collect());
        }

        return StockListResource::collection(
            Stock::query()
                ->with([$table])
                ->join($table, "{$table}.stock_id", '=', 'stocks.id')
                ->whereIn('stocks.local_stock_id', $ids)
                ->where("{$table}.quantity", '>', 0)
                ->orderByRaw('FIELD(stocks.local_stock_id, ' . implode(',', $ids) . ')')
                ->limit($limit)
                ->select('stocks.*')
                ->get()
        );
    }

    /**
     * @param int $limit
     * @return AnonymousResourceCollection
     */
    public static function newArrivals(int $limit =25) : AnonymousResourceCollection
    {
        $stockID =  NewStockArrival::query()->orderBy("id", "DESC")
            ->where('app_id', ApplicationEnvironment::$id)->limit($limit)
            ->pluck("stock_id")->toArray();

        return StockListResource::collection(
            Stock::whereIn('id', $stockID)
                ->whereHas(ApplicationEnvironment::$stock_model_string, function ($query) {
                    $query->where('quantity', ">",  "1");
                })
                ->get()
        );
    }

    /**
     * @return array
     */
    public static function topBrands() : array
    {
        $manufacturers = Manufacturer::whereHas('media')->get();
        return [
            "id" => mt_rand(),
            "brands" => GeneralResource::collection($manufacturers),
            "label" => "Top Brands",
        ];
    }


    public static function lowestClassifications() : array
    {
        $classifications = [
            "Anti-Malaria Injection" => "💉",
            "Anti-Biotics" => "🩺🫃",
            "Multivitamins" => "💊🍊",
            "Anti-Diabetic" => "🩸🧪",
            "Anti-Malaria" => "🦟",
            "Anti-Allergy" => "🫁💊"
        ];
        $specialClassifications = Classification::whereIn("name", array_keys($classifications))->get();
        $lowestPriceClassification = [];
        foreach ($specialClassifications as $specialClassification) {

            $stock = $specialClassification->stocks()
                ->where('admin_status', '1')
                ->with(ApplicationEnvironment::$stock_model_string)
                ->whereHas(ApplicationEnvironment::$stock_model_string, function ($query) {
                    $query->where('quantity', ">", "1");
                })
                ->get()
                ->sortBy(function ($stock) {
                    return optional($stock->{ApplicationEnvironment::$stock_model_string})->price;
                })
                ->first();

            if ($stock) {
                $lowestPriceClassification[] =[
                    "id" => $specialClassification->id,
                    "price" => money($stock->{ApplicationEnvironment::$stock_model_string}->price),
                    "name" => $specialClassification->name,
                    "icon"  => $classifications[Str::title($specialClassification->name)],
                    "seeAll" => "stock/".$specialClassification->id."/by_classification"
                ];
            }
        }
        return $lowestPriceClassification;
    }

    public static function lowestClassificationsRetail() : array
    {
        $classifications = [
            "Anti-Malaria" => "🦟",
            "Analgesics" => "🙂🤕",
            "Vitamins" => "💊🍊",
            "Antacids" => "🥛🫄",
            "Baby Products" => "👶🍼",
            "Anti-Biotics" => "🛡️🦠"
        ];
        $specialClassifications = Classification::whereIn("name", array_keys($classifications))->get();
        $lowestPriceClassification = [];
        foreach ($specialClassifications as $specialClassification) {

            $stock = $specialClassification->stocks()
                ->where('admin_status', '1')
                ->with(ApplicationEnvironment::$stock_model_string)
                ->whereHas(ApplicationEnvironment::$stock_model_string, function ($query) {
                    $query->where('quantity', ">", "1");
                })
                ->get()
                ->sortBy(function ($stock) {
                    return optional($stock->{ApplicationEnvironment::$stock_model_string})->price;
                })
                ->first();

            if ($stock) {
                $lowestPriceClassification[] =[
                    "id" => $specialClassification->id,
                    "price" => money($stock->{ApplicationEnvironment::$stock_model_string}->price),
                    "name" => $specialClassification->name,
                    "icon"  => $classifications[Str::title($specialClassification->name)],
                    "seeAll" => "stock/".$specialClassification->id."/by_classification"
                ];
            }
        }
        return $lowestPriceClassification;
    }


    public static function ImageSlider() :array
    {
        return [
            [
                "name" => "Injections 💉",
                "id" => mt_rand(),
                "banner" => "https://eu2.contabostorage.com/49e6c10078694e4e91ffb15941b37dc9:psgdc/psgdc/5032/slide-1.jpeg",
                "seeAll" => "stock/49/by_classification"
            ],
            [
                "name" => "Multivitamins 💊🍊",
                "id" => mt_rand(),
                "banner" => "https://eu2.contabostorage.com/49e6c10078694e4e91ffb15941b37dc9:psgdc/psgdc/5033/slide-2.jpeg",
                "seeAll" => "stock/9/by_classification"
            ]
        ];
    }


    /**
     * @param int $limit
     * @return AnonymousResourceCollection
     */
    public static function topSellingProduct(int $limit =25) : AnonymousResourceCollection
    {
        $cacheKey = 'top_selling_stock_ids:' . ApplicationEnvironment::$model_id . ':' . $limit;
        $bestSellingProduct = Cache::remember($cacheKey, 1800, function () use ($limit) {
            return OrderProduct::query()->select("stock_id")
                ->where('app_id', ApplicationEnvironment::$model_id)
                ->groupBy('stock_id')
                ->orderByRaw('COUNT(*) DESC')
                ->limit($limit)
                ->pluck("stock_id")
                ->toArray();
        });

        return StockListResource::collection(
            Stock::query()->whereIn("id", $bestSellingProduct)->get()
        );

    }
}
