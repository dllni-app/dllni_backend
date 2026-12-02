<?php

declare(strict_types=1);

use App\Services\Search\MeilisearchCatalogGateway;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config([
        'meilisearch_catalog.enabled'=>true,
        'meilisearch_catalog.url'=>'http://127.0.0.1:17700',
        'meilisearch_catalog.search_key'=>'test-only',
        'meilisearch_catalog.indexes.meals'=>'poc_meals',
        'meilisearch_catalog.indexes.restaurants'=>'poc_restaurants',
        'meilisearch_catalog.indexes.products'=>'poc_products',
    ]);
});

function multiCatalogHit(int $id): array
{
    return ['id'=>$id,'_rankingScore'=>0.98,'_rankingScoreDetails'=>['words'=>['score'=>1]]];
}

function multiCatalogQueries(): array
{
    return [
        ['key'=>'meals','kind'=>'meals','payload'=>['query'=>'chicken','restaurant_id'=>5,'top_k'=>1000]],
        ['key'=>'restaurants','kind'=>'restaurants','payload'=>['query'=>'chicken','top_k'=>1000]],
    ];
}

it('retrieves independently ranked catalogs in a single request', function (): void {
    Http::fake(['http://127.0.0.1:17700/multi-search'=>Http::response(['results'=>[
        ['indexUid'=>'poc_meals','hits'=>[multiCatalogHit(13),multiCatalogHit(7)]],
        ['indexUid'=>'poc_restaurants','hits'=>[multiCatalogHit(5)]],
    ]])]);
    $result=app(MeilisearchCatalogGateway::class)->searchMany(multiCatalogQueries(),0.0);
    expect(array_column($result['meals'],'id'))->toBe([13,7])
        ->and(array_column($result['restaurants'],'id'))->toBe([5]);
    Http::assertSentCount(1);
    Http::assertSent(fn($r)=>$r['queries'][0]['filter']===['restaurant_id = 5']
        && $r['queries'][0]['limit']===1000 && !isset($r['queries'][0]['hybrid'],$r['queries'][1]['hybrid']));
});

it('rejects partial or incorrectly ordered multi-search responses', function (array $results): void {
    Http::fake(['http://127.0.0.1:17700/multi-search'=>Http::response(['results'=>$results])]);
    expect(app(MeilisearchCatalogGateway::class)->searchMany(multiCatalogQueries(),0.0))->toBeNull();
})->with([
    'partial'=>[[['indexUid'=>'poc_meals','hits'=>[]]]],
    'wrong order'=>[[['indexUid'=>'poc_restaurants','hits'=>[]],['indexUid'=>'poc_meals','hits'=>[]]]],
    'missing hits'=>[[['indexUid'=>'poc_meals','hits'=>[]],['indexUid'=>'poc_restaurants']]],
]);

it('retains the existing supermarket batch keys and empty-query handling', function (): void {
    Http::fake(['http://127.0.0.1:17700/multi-search'=>Http::response(['results'=>[
        ['indexUid'=>'poc_products','hits'=>[multiCatalogHit(7)]],
        ['indexUid'=>'poc_products','hits'=>[]],
    ]])]);
    $rows=app(MeilisearchCatalogGateway::class)->batchSearch([
        ['key'=>'a','query'=>'milk'],['key'=>'blank','query'=>''],['key'=>'b','query'=>'bread'],
    ]);
    expect(array_keys($rows))->toBe(['a','blank','b'])
        ->and(array_column($rows['a'],'id'))->toBe([7])
        ->and($rows['blank'])->toBe([])
        ->and($rows['b'])->toBe([]);
    Http::assertSentCount(1);
});

it('rejects duplicate keys without contacting the provider', function (): void {
    Http::fake();
    $queries=multiCatalogQueries();
    $queries[1]['key']='meals';
    expect(app(MeilisearchCatalogGateway::class)->searchMany($queries,0.0))->toBeNull();
    Http::assertNothingSent();
});
