<?php

declare(strict_types=1);

use App\Services\Search\CatalogSearchWindow;
use Database\Factories\CategoryFactory;
use Database\Factories\ProductFactory;
use Database\Factories\SmProductFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Modules\Resturants\Models\Restaurant;
use Modules\Supermarket\Models\SmStore;

function paginateCatalogProvider(string $provider, string $kind, array $ids): void
{
    $legacyConfig = $kind === 'meals' ? 'restaurant_products' : $kind;
    $idKey = $kind === 'stores' ? 'store_id' : 'product_id';
    config([
        'meilisearch_catalog.enabled' => $provider === 'meili',
        'meilisearch_catalog.url' => 'http://127.0.0.1:17700',
        'meilisearch_catalog.search_key' => 'test-only',
        'meilisearch_catalog.indexes.'.$kind => 'poc_'.$kind,
        'services.dallelni_search.auth_token' => 'test-only',
        'services.dallelni_search.'.$legacyConfig.'_base_url' => 'https://pagination.test/'.$kind,
        'services.dallelni_search.meal_index_enabled' => false,
    ]);
    Http::fake(function (Request $request) use ($provider, $kind, $ids, $idKey) {
        $expected = $provider === 'meili'
            ? 'http://127.0.0.1:17700/indexes/poc_'.$kind.'/search'
            : 'https://pagination.test/'.$kind.'/search';
        expect($request->url())->toBe($expected);
        $limit = (int) ($request[$provider === 'meili' ? 'limit' : 'top_k'] ?? 0);
        $selected = array_slice($ids, 0, $limit);
        return Http::response($provider === 'meili'
            ? ['hits' => array_map(fn ($id) => ['id'=>$id,'_rankingScore'=>0.98,'_rankingScoreDetails'=>['words'=>['score'=>1]]], $selected)]
            : ['results' => array_map(fn ($id) => [$idKey=>$id,'score'=>0.98],$selected)]);
    });
}

it('reports stable hydrated product pagination when the provider respects the candidate limit', function (string $provider): void {
    $store = SmStore::factory()->create(['is_active'=>true,'suspension_until'=>null]);
    $ids = SmProductFactory::new()->count(5)->create(['store_id'=>$store->id,'name'=>'Fresh Milk','is_available'=>true])->modelKeys();
    paginateCatalogProvider($provider,'products',$ids);
    $path = '/api/v1/user/supermarket/products/search?query=milk&perPage=2';
    $first=$this->getJson($path.'&page=1')->assertOk()->assertJsonPath('meta.total',5)->assertJsonPath('meta.last_page',3);
    $second=$this->getJson($path.'&page=2')->assertOk()->assertJsonPath('meta.total',5);
    $third=$this->getJson($path.'&page=3')->assertOk()->assertJsonPath('meta.total',5);
    expect(array_merge(array_column($first->json('data'),'id'),array_column($second->json('data'),'id'),array_column($third->json('data'),'id')))->toBe($ids);
    Http::assertSentCount(3);
    Http::assertSent(fn ($request) => (int) $request[$provider==='meili'?'limit':'top_k'] === CatalogSearchWindow::DEFAULT_LIMIT);
})->with(['legacy','meili']);

it('reports stable meal pagination instead of presenting the first page as the final page', function (string $provider): void {
    config(['services.dallelni_search.meal_index_enabled'=>false]);
    $restaurant=Restaurant::factory()->create(['is_active'=>true]);
    $category=CategoryFactory::new()->create(['restaurant_id'=>$restaurant->id]);
    $ids=ProductFactory::new()->count(5)->create(['restaurant_id'=>$restaurant->id,'category_id'=>$category->id,'name'=>'Chicken Burger','is_available'=>true])->modelKeys();
    paginateCatalogProvider($provider,'meals',$ids);
    $path='/api/v1/user/restaurants/products/search?text=burger&perPage=2';
    $first=$this->getJson($path.'&page=1')->assertOk()->assertJsonPath('meta.total',5)->assertJsonPath('meta.last_page',3);
    $second=$this->getJson($path.'&page=2')->assertOk()->assertJsonPath('meta.total',5);
    $third=$this->getJson($path.'&page=3')->assertOk()->assertJsonPath('meta.total',5);
    expect(array_merge(array_column($first->json('data'),'id'),array_column($second->json('data'),'id'),array_column($third->json('data'),'id')))->toBe($ids);
    Http::assertSentCount(3);
})->with(['legacy','meili']);

it('preserves explicit top_k limits on the bounded catalog search', function (string $provider): void {
    $store=SmStore::factory()->create(['is_active'=>true,'suspension_until'=>null]);
    $ids=SmProductFactory::new()->count(5)->create(['store_id'=>$store->id,'name'=>'Fresh Milk','is_available'=>true])->modelKeys();
    paginateCatalogProvider($provider,'products',$ids);
    $this->getJson('/api/v1/user/supermarket/products/search?query=milk&perPage=1&top_k=2')
        ->assertOk()->assertJsonPath('meta.total',2)->assertJsonPath('meta.last_page',2);
    Http::assertSent(fn ($request) => (int) $request[$provider==='meili'?'limit':'top_k'] === 2);
})->with(['legacy','meili']);
