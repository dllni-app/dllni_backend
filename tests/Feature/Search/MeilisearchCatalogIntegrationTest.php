<?php

declare(strict_types=1);

use App\Services\Search\MeilisearchCatalogGateway;
use Database\Factories\SmCategoryFactory;
use Database\Factories\SmProductFactory;
use Illuminate\Support\Facades\Http;
use Modules\Supermarket\Models\SmStore;

function fakeCatalogSearch(string $provider, string $kind, array $ids): void
{
    $legacyKind = $kind === 'stores' ? 'stores' : 'products';
    $idField = $kind === 'stores' ? 'store_id' : 'product_id';
    config([
        'meilisearch_catalog.enabled' => $provider === 'meili',
        'meilisearch_catalog.url' => 'http://127.0.0.1:17700',
        'meilisearch_catalog.search_key' => 'test-only',
        'meilisearch_catalog.indexes.'.$kind => 'poc_'.$kind,
        'services.dallelni_search.auth_token' => 'test-only',
        'services.dallelni_search.'.$legacyKind.'_base_url' => 'https://search-provider.test/'.$kind,
    ]);
    if ($provider === 'meili') {
        Http::fake([
            'http://127.0.0.1:17700/indexes/poc_'.$kind.'/search' => Http::response([
                'hits' => array_map(fn ($id) => ['id' => $id, '_rankingScore' => 0.98, '_rankingScoreDetails' => ['words' => ['score' => 1]]], $ids),
            ]),
        ]);
    } else {
        Http::fake([
            'https://search-provider.test/'.$kind.'/search' => Http::response([
                'results' => array_map(fn ($id) => [$idField => $id, 'score' => 0.98], $ids),
            ]),
        ]);
    }
}

it('never trusts a search hit outside the authenticated store', function (string $provider): void {
    $context = actingAsSupermarketSeller();
    $owned = SmProductFactory::new()->create(['store_id' => $context->store->id, 'name' => 'Fresh Milk', 'price' => 10, 'is_available' => true]);
    $otherStore = SmStore::factory()->create();
    $foreign = SmProductFactory::new()->create(['store_id' => $otherStore->id, 'name' => 'Foreign Milk', 'price' => 10, 'is_available' => true]);
    fakeCatalogSearch($provider, 'products', [$foreign->id, $owned->id]);

    $response = $this->getJson('/api/v1/sm-products/search?query=milk');
    $response->assertOk();
    expect(collect($response->json('data'))->pluck('id')->all())->toBe([$owned->id]);
    Http::assertSent(fn ($request) => $provider === 'meili'
        ? in_array('store_id = '.$context->store->id, $request['filter'], true)
        : (string) $request['store_id'] === (string) $context->store->id);
})->with(['legacy', 'meili']);

it('rechecks requested store, category, price and availability in MySQL', function (string $provider): void {
    $store = SmStore::factory()->create(['is_active'=>true,'suspension_until'=>null]);
    $otherStore = SmStore::factory()->create(['is_active'=>true,'suspension_until'=>null]);
    $category = SmCategoryFactory::new()->create(['store_id'=>$store->id]);
    $otherCategory = SmCategoryFactory::new()->create(['store_id'=>$store->id]);
    $base = ['store_id'=>$store->id,'category_id'=>$category->id,'name'=>'Fresh Milk','price'=>10,'is_available'=>true];
    $valid = SmProductFactory::new()->create($base);
    $wrongStore = SmProductFactory::new()->create(array_replace($base,['store_id'=>$otherStore->id]));
    $wrongCategory = SmProductFactory::new()->create(array_replace($base,['category_id'=>$otherCategory->id]));
    $expensive = SmProductFactory::new()->create(array_replace($base,['price'=>90]));
    $unavailable = SmProductFactory::new()->create(array_replace($base,['is_available'=>false]));
    fakeCatalogSearch($provider,'products',[$wrongStore->id,$wrongCategory->id,$expensive->id,$unavailable->id,$valid->id]);
    $url = '/api/v1/user/supermarket/products/search?'.http_build_query(['query'=>'milk','store_id'=>$store->id,'category_id'=>$category->id,'price_min'=>0,'price_max'=>20,'is_available'=>1]);
    $response = $this->getJson($url)->assertOk();
    expect(collect($response->json('data'))->pluck('id')->all())->toBe([$valid->id]);
})->with(['legacy', 'meili']);

it('rechecks current store rating and featured status', function (string $provider): void {
    $good = SmStore::factory()->create(['name'=>'Milk Market','is_active'=>true,'is_featured'=>true,'average_rating'=>4.5,'suspension_until'=>null]);
    $low = SmStore::factory()->create(['name'=>'Milk Shop','is_active'=>true,'is_featured'=>true,'average_rating'=>2,'suspension_until'=>null]);
    $notFeatured = SmStore::factory()->create(['name'=>'Milk Store','is_active'=>true,'is_featured'=>false,'average_rating'=>4.5,'suspension_until'=>null]);
    fakeCatalogSearch($provider,'stores',[$low->id,$notFeatured->id,$good->id]);
    $response = $this->getJson('/api/v1/user/supermarket/stores?query=milk&is_featured=1&average_rating_min=4')->assertOk();
    expect(collect($response->json('data'))->pluck('id')->all())->toBe([$good->id]);
})->with(['legacy','meili']);

it('returns a safe failure for malformed Meilisearch responses and unsupported filters', function (): void {
    config([
        'meilisearch_catalog.enabled'=>true,
        'meilisearch_catalog.url'=>'http://127.0.0.1:17700',
        'meilisearch_catalog.search_key'=>'test-only',
        'meilisearch_catalog.indexes.products'=>'poc_products',
    ]);
    Http::fake(['http://127.0.0.1:17700/indexes/poc_products/search'=>Http::response(['hits'=>['unexpected'=>'row']])]);
    $gateway = app(MeilisearchCatalogGateway::class);
    expect($gateway->search('products',['query'=>'milk']))->toBeNull()
        ->and($gateway->search('products',['query'=>'milk','store_id'=>'1 OR 1=1']))->toBeNull()
        ->and($gateway->search('products',['query'=>'']))->toBe([]);
    Http::assertSentCount(1);
});

it('rejects only weak vector candidates without treating lexical ranks as cosine similarity', function (): void {
    config([
        'meilisearch_catalog.enabled'=>true,
        'meilisearch_catalog.url'=>'http://127.0.0.1:17700',
        'meilisearch_catalog.search_key'=>'test-only',
        'meilisearch_catalog.indexes.products'=>'poc_products',
        'meilisearch_catalog.minimum_vector_similarity'=>0.92,
    ]);
    Http::fake(['http://127.0.0.1:17700/indexes/poc_products/search'=>Http::response(['hits'=>[
        ['id'=>1,'_rankingScore'=>0.91,'_rankingScoreDetails'=>['vectorSort'=>['similarity'=>0.91]]],
        ['id'=>2,'_rankingScore'=>0.95,'_rankingScoreDetails'=>['vectorSort'=>['similarity'=>0.95]]],
        ['id'=>3,'_rankingScore'=>0.99,'_rankingScoreDetails'=>['words'=>['score'=>1]]],
    ]])]);
    $rows = app(MeilisearchCatalogGateway::class)->search('products',['query'=>'milk']);
    expect(array_column($rows,'id'))->toBe([2,3])
        ->and($rows[0]['score'])->toBeLessThanOrEqual(0.91)
        ->and($rows[1]['score'])->toBe(0.89);
});
