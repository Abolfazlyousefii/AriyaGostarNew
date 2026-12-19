<?php

namespace Themes\DefaultTheme\src\Controllers;

use Carbon\Carbon;
use App\Models\Price;
use App\Models\Brand;
use App\Models\Product;
use App\Models\Category;
use Illuminate\Http\Request;
use Morilog\Jalali\Jalalian;
use App\Models\AttributeGroup;
use Illuminate\Validation\Rule;
use App\Models\SpecificationGroup;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use App\Services\Catalog\ProductCatalogService;

class ProductController extends Controller
{

    public function index(Request $request)
    {
        $now = now();
        $effectivePriceSql = Price::effectiveDirectRawSql();

        $query = Product::detectLang()
            ->published()
            ->with(['category', 'brand', 'labels', 'lowestPrice']);

        $search = trim((string) $request->input('q', $request->input('s', '')));
        if ($search !== '') {
            $query->search($search);
        }

        $selectedCategoryIds = collect((array) $request->input('categories', []))
            ->filter(fn ($id) => is_numeric($id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($selectedCategoryIds->isNotEmpty()) {
            $categoryIds = collect();

            Category::whereIn('id', $selectedCategoryIds)->get()->each(function (Category $category) use ($categoryIds) {
                $categoryIds->push(...$category->allChildCategories());
            });

            $categoryIds = $categoryIds->merge($selectedCategoryIds)->unique()->values()->all();

            $query->where(function ($categoryQuery) use ($categoryIds) {
                $categoryQuery
                    ->whereIn('products.category_id', $categoryIds)
                    ->orWhereHas('categories', function ($relationQuery) use ($categoryIds) {
                        $relationQuery->whereIn('categories.id', $categoryIds);
                    });
            });
        }

        $selectedBrandIds = collect((array) $request->input('brands', []))
            ->filter(fn ($id) => is_numeric($id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($selectedBrandIds->isNotEmpty()) {
            $query->whereIn('products.brand_id', $selectedBrandIds->all());
        }

        if ($request->boolean('in_stock')) {
            $query->available();
        }

        if ($request->boolean('discounted')) {
            $query->discount();
        }

        $priceStats = Price::query()
            ->where('stock', '>', 0)
            ->whereHas('product', function ($productQuery) {
                $productQuery->detectLang()->published();
            })
            ->selectRaw(
                "MIN({$effectivePriceSql}) AS min_price, MAX({$effectivePriceSql}) AS max_price",
                array_merge(Price::directPriceBindings($now), Price::directPriceBindings($now))
            )
            ->first();

        $catalogMinPrice = max(0, (int) ($priceStats->min_price ?? 0));
        $catalogMaxPrice = max($catalogMinPrice, (int) ($priceStats->max_price ?? 0));
        $priceRange = max(0, $catalogMaxPrice - $catalogMinPrice);
        $firstPriceLevelEnd = (int) floor($catalogMinPrice + ($priceRange / 3));
        $secondPriceLevelEnd = (int) floor($catalogMinPrice + (($priceRange * 2) / 3));

        $minPrice = $request->filled('min_price') ? max(0, (int) $request->input('min_price')) : null;
        $maxPrice = $request->filled('max_price') ? max(0, (int) $request->input('max_price')) : null;

        if ($minPrice === null && $maxPrice === null && $priceRange > 0) {
            switch ($request->input('price_level')) {
                case 'economy':
                    $minPrice = $catalogMinPrice;
                    $maxPrice = $firstPriceLevelEnd;
                    break;
                case 'midrange':
                    $minPrice = $firstPriceLevelEnd + 1;
                    $maxPrice = $secondPriceLevelEnd;
                    break;
                case 'premium':
                    $minPrice = $secondPriceLevelEnd + 1;
                    $maxPrice = $catalogMaxPrice;
                    break;
            }
        }

        if ($minPrice !== null) {
            $query->whereHas('prices', function ($priceQuery) use ($effectivePriceSql, $now, $minPrice) {
                $priceQuery
                    ->where('stock', '>', 0)
                    ->whereRaw("({$effectivePriceSql}) >= ?", array_merge(Price::directPriceBindings($now), [$minPrice]));
            });
        }

        if ($maxPrice !== null) {
            $query->whereHas('prices', function ($priceQuery) use ($effectivePriceSql, $now, $maxPrice) {
                $priceQuery
                    ->where('stock', '>', 0)
                    ->whereRaw("({$effectivePriceSql}) <= ?", array_merge(Price::directPriceBindings($now), [$maxPrice]));
            });
        }

        $query->orderByStock();

        switch ($request->input('sort', 'latest')) {
            case 'most_viewed':
                $query->orderByDesc('products.view');
                break;
            case 'best_selling':
                $query->orderBySale('desc');
                break;
            case 'price_asc':
                $query->orderByPrice('asc');
                break;
            case 'price_desc':
                $query->orderByPrice('desc');
                break;
            default:
                $query->latest('products.created_at');
                break;
        }

        $products = $query->paginate(20)->withQueryString();

        $categories = Category::detectLang()
            ->published()
            ->where('type', 'productcat')
            ->orderBy('ordering')
            ->get();

        $brands = Brand::detectLang()
            ->whereHas('products', function ($productQuery) {
                $productQuery->detectLang()->published();
            })
            ->orderBy('name')
            ->get();

        $priceLevels = [
            'economy' => [$catalogMinPrice, $firstPriceLevelEnd],
            'midrange' => [$firstPriceLevelEnd + 1, $secondPriceLevelEnd],
            'premium' => [$secondPriceLevelEnd + 1, $catalogMaxPrice],
        ];

        return view('front::products.index', compact(
            'products',
            'categories',
            'brands',
            'catalogMinPrice',
            'catalogMaxPrice',
            'priceLevels'
        ));
    }

    public function category(Category $category)
    {
        $this->isShowable($category);

        if ($category->childrenCategories()->published()->count()) {
            return view('front::products.category', compact('category'));
        }

        return redirect()->route('front.products.category-products', ['category' => $category]);
    }

    public function categoryProducts(Category $category, Request $request)
    {
        $this->isShowable($category);

        $ids = $category->allPublishedProducts()->pluck('id');

        $query = Product::detectLang()
            ->published()
            ->whereIn('products.id', $ids);

        $data = app(ProductCatalogService::class)->build($query, $request, $category);

        return view('front::products.category-products', array_merge($data, [
            'category' => $category,
            'categoryContext' => $category,
            'catalogTitle' => $category->title,
            'filterAction' => route('front.products.category-products', ['category' => $category]),
            'filterResetUrl' => route('front.products.category-products', ['category' => $category]),
            'showCategoryFilter' => false,
        ]));
    }

    public function categorySpecials(Category $category, Request $request)
    {
        $this->isShowable($category);

        $ids = $category->allPublishedProducts()->pluck('id');

        $query = Product::detectLang()
            ->published()
            ->special()
            ->whereIn('products.id', $ids);

        $data = app(ProductCatalogService::class)->build($query, $request, $category);

        return view('front::products.category-products', array_merge($data, [
            'category' => $category,
            'categoryContext' => $category,
            'catalogTitle' => $category->title,
            'filterAction' => route('front.products.category-specials', ['category' => $category]),
            'filterResetUrl' => route('front.products.category-specials', ['category' => $category]),
            'showCategoryFilter' => false,
        ]));
    }

    public function search(Request $request)
    {
        $query = Product::detectLang()->published();

        $data = app(ProductCatalogService::class)->build($query, $request);

        return view('front::products.search', array_merge($data, [
            'catalogTitle' => trans('front::messages.products.looking-for') . ' ' . trim((string) $request->q),
            'filterAction' => route('front.products.search'),
            'filterResetUrl' => route('front.products.search', ['q' => $request->q]),
        ]));
    }

    public function specials(Request $request)
    {
        $query = Product::detectLang()
            ->published()
            ->special();

        $data = app(ProductCatalogService::class)->build($query, $request);

        return view('front::products.specials', array_merge($data, [
            'catalogTitle' => trans('front::messages.products.special-products'),
            'filterAction' => route('front.products.specials'),
            'filterResetUrl' => route('front.products.specials'),
        ]));
    }

    public function discount(Request $request)
    {
        $query = Product::detectLang()
            ->published()
            ->available()
            ->discount();

        $data = app(ProductCatalogService::class)->build($query, $request);

        return view('front::products.discounts', array_merge($data, [
            'catalogTitle' => trans('front::messages.products.discounted-products'),
            'filterAction' => route('front.products.discount'),
            'filterResetUrl' => route('front.products.discount'),
            'showDiscountFilter' => false,
        ]));
    }

    public function ajax_search(Request $request)
    {
        $products = Product::detectLang()
            ->published()
            ->search($request->q)
            ->orderByStock()
            ->latest()
            ->take(7)
            ->get();

        $results = [];

        foreach ($products as $product) {
            $results[] = [
                'title'      => $product->title,
                'link'       => route('front.products.show', ['product' => $product]),
                'image'      => $product->image ? asset($product->image) : asset('/no-image-product.png'),
                'category'   => $product->category ? $product->category->title :  trans('front::messages.controller.no-category'),
                'price'      => $product->getLowestPrice(),
            ];
        }

        return response($results);
    }

    public function cardVariants(Product $product)
    {
        if (!$product->isShowable() || !$product->usesVariantInventoryCodes()) {
            abort(404);
        }

        $variantPrices = $product->prices()
            ->with(['get_attributes.group'])
            ->orderBy('ordering')
            ->orderBy('id')
            ->get();

        return view(
            'front::products.partials.quick-variants-modal-content',
            compact('product', 'variantPrices')
        );
    }
    public function show(Product $product)
    {
        if (!$product->isShowable()) {
            abort(404);
        }

        if ($product->category) {
            $related_products = Product::published()
                ->where('id', '!=', $product->id)
                ->where('category_id', $product->category->id)
                ->orderByStock()
                ->latest()
                ->take(6)
                ->get();
        } else {
            $related_products = Product::published()
                ->where('id', '!=', $product->id)
                ->whereNull('category_id')
                ->orderByStock()
                ->latest()
                ->take(6)
                ->get();
        }

        $product->load(['comments' => function ($query) {
            $query->whereNull('comment_id')->where('status', 'accepted')->latest();
        }]);

        $reviews = $product->reviews()
            ->accepted()
            ->latest()
            ->take(10)
            ->get();

        $selected_price = $product->getPrices()->first();
        $variant_prices = $product->prices()
            ->with(['get_attributes.group'])
            ->orderBy('ordering')
            ->orderBy('id')
            ->get();

        $attributeGroups = AttributeGroup::detectLang()->orderBy('ordering')->get();

        $similar_products_count = Product::whereNotIn('id', [$product->id])
            ->whereNotNull('spec_type_id')
            ->where('spec_type_id', $product->spec_type_id)
            ->published()
            ->count();

        $show_prices_chart = option('dt_show_price_change_chart', 'yes') == 'yes';

        $product->increaseViewCount();

        $stocktakeReview = $this->stocktakeReview($product);

        return view('front::products.show', compact(
            'product',
            'related_products',
            'attributeGroups',
            'similar_products_count',
            'selected_price',
            'variant_prices',
            'show_prices_chart',
            'reviews',
            'stocktakeReview',
        ));
    }

    public function download(Price $price, Request $request)
    {
        if (!$price->product->isDownload()) {
            abort(404);
        }

        if (!$price->isDownloadable()) {
            abort(403);
        }

        $mac  = (string) $request->query('mac', '');
        $time = filter_var(
            $request->query('time'),
            FILTER_VALIDATE_INT
        );

        /*
         * The signed timestamp stored in the link is the expiry moment.
         * Reject missing, malformed and expired links before checking the MAC.
         */
        if (!$time || $time <= Carbon::now()->getTimestamp() || $mac === '') {
            return view('front::errors.errors')->with(
                'message',
                trans('front::messages.controller.download-link-failed')
            );
        }

        $hash  = config('app.key') . $time . $price->id;
        $check = Hash::check($hash, $mac);
        $file  = $price->file;

        if (!$file || !Storage::disk($file->disk)->exists('product-files/' . $file->file)) {
            return view('front::errors.errors')->with('message', 'فایل یافت نشد');
        }

        if ($check) {
            return Storage::disk($file->disk)->download('product-files/' . $file->file);
        }

        return view('front::errors.errors')->with(
            'message',
            trans('front::messages.controller.download-link-failed')
        );
    }

    public function comments(Product $product, Request $request)
    {
        $this->validate($request, [
            'body'       => 'required|string|max:1000',
            'comment_id' => [
                'nullable',
                Rule::exists('comments', 'id')->where(function ($query) {
                    $query->where('comment_id', null);
                }),
            ],
        ]);

        $comment = $product->comments()->create([
            'body'       => $request->body,
            'comment_id' => $request->comment_id,
            'user_id'    => auth()->user()->id
        ]);

        if (auth()->user()->isAdmin()) {
            $comment->update([
                'status' => 'accepted'
            ]);
        }

        return response('success');
    }

    public function prices(Product $product, Request $request)
    {
        $request->validate([
            'groups' => 'required|array',
            'groups.*' => 'required|exists:attributes,id'
        ]);

        $query = $product->getPrices();
        $count = 0;
        $attributeGroups = AttributeGroup::detectLang()->orderBy('ordering')->get();


        do {
            $query = $query->whereHas('get_attributes', function ($q) use ($request, $count) {
                $q->where('attribute_id', $request->groups[$count]);
            });

            $query2 = clone $query;

            if (isset($request->groups[$count + 1])) {
                $query2 = $query2->whereHas('get_attributes', function ($q) use ($request, $count) {
                    $q->where('attribute_id', $request->groups[$count + 1]);
                })->first();
            }

            if (!$query2 || !isset($request->groups[$count + 1])) {
                break;
            }

            $count++;
        } while (true);

        $selected_price = $query->first();
        $variant_prices = $product->prices()
            ->with(['get_attributes.group'])
            ->orderBy('ordering')
            ->orderBy('id')
            ->get();

        $stocktakeReview = $this->stocktakeReview($product);
        return view('front::products.partials.product-info', compact(
            'product',
            'selected_price',
            'variant_prices',
            'attributeGroups',
            'stocktakeReview'
        ));
    }

    private function stocktakeReview(Product $product): array
    {
        return $product->isPhysical()
            ? app(\App\Services\Inventory\InventoryCountAvailability::class)->forProduct((int) $product->id, (string) $product->title)
            : ['blocked' => false, 'message' => null];
    }

    public function compare($product1, $product2 = null, $product3 = null)
    {
        $product1 = Product::whereHas('specType')->findOrFail($product1);
        $products[] = $product1;
        $products_id[] = $product1->id;

        $groups_id = $product1->specificationGroups()->pluck('specification_groups.id')->unique()->toArray();

        if ($product2) {
            $product2 = Product::whereNotIn('id', $products_id)->where('spec_type_id', $product1->spec_type_id)->findOrFail($product2);
            $products[] = $product2;
            $products_id[] = $product2->id;

            $groups_id = array_merge($groups_id, $product2->specificationGroups()->pluck('specification_groups.id')->unique()->toArray());
        }

        if ($product3) {
            $product3 = Product::whereNotIn('id', $products_id)->where('spec_type_id', $product1->spec_type_id)->findOrFail($product3);
            $products[] = $product3;

            $groups_id = array_merge($groups_id, $product3->specificationGroups()->pluck('specification_groups.id')->unique()->toArray());
        }

        $groups_id = array_unique($groups_id);
        $products = collect($products);

        $groups = SpecificationGroup::whereIn('id', $groups_id)->orderByRaw('FIELD(id,' . implode(',', $groups_id) . ')')->get();

        return view('front::products.compare', compact('groups', 'products'));
    }

    public function similarCompare(Request $request)
    {
        $request->validate([
            'search'     => 'required|string',
            'products'   => 'required|array',
            'products.*' => 'required|exists:products,id',
            'current_url' => 'required|string',
        ]);

        $current_url = $request->current_url;
        $products_id = $request->products;
        $spec_type = Product::find(reset($products_id))->spec_type_id;

        $similar_products = Product::detectLang()->published()->whereNotIn('id', $products_id)
            ->where(function ($query) use ($request) {
                $query->where('title', 'like', '%' . $request->search . '%')->orWhere('title', 'like', '%' . $request->search . '%');
            })
            ->where('spec_type_id', $spec_type)
            ->orderByStock()
            ->take(20)
            ->get();

        $products = Product::whereIn('id', $products_id)->get();

        return view('front::products.partials.compare-modal', compact('similar_products', 'products', 'current_url'));
    }

    public function priceChart(Price $price)
    {
        $data = $this->getPriceData($price);

        return response()->json(['data' => $data]);
    }

    private function getPriceData($price)
    {
        $data = [];

        for ($i = 0; $i <= 30; $i++) {
            $date             = Jalalian::now()->subDays($i)->format('%d %B');
            $data[$i]['date'] = $date;

            $last_date = $price->changes()
                ->whereDate('price_changes.created_at', '<=', now()->subDays($i))
                ->latest('price_changes.created_at')
                ->first();

            if (!$last_date) {
                $data[$i]['price']          = null;
                $data[$i]['discount_price'] = null;
                $data[$i]['discount']       = null;

                continue;
            }

            $last_min_price = $price->changes()->whereDate('price_changes.created_at', $last_date->created_at)->orderBy(DB::raw("`price` - (`price` * `discount` / 100)"))->first();
            $data[$i]['price']          = $last_min_price->price;
            $data[$i]['discount_price'] = $last_min_price->price - ($last_min_price->price * $last_min_price->discount / 100);
            $data[$i]['discount']       = $last_min_price->discount;
        }

        return $data;
    }

    private function isShowable(Category $category)
    {
        if ($category->type != 'productcat' || !$category->isPublished()) {
            abort(404);
        }
    }

    public function shortLink($id)
    {
        $product = Product::findOrfail($id);

        return redirect()->route('front.products.show', ['product' => $product]);
    }
}
