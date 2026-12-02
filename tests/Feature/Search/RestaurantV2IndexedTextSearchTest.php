<?php

declare(strict_types=1);

use Database\Factories\CategoryFactory;
use Database\Factories\ProductFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Modules\Resturants\Models\Restaurant;

beforeEach(function (): void {
    // Model the existing MySQL scalar functions only in the SQLite test connection.
    if (DB::connection()->getDriverName() === 'sqlite') {
        DB::connection()->getPdo()->sqliteCreateFunction('GREATEST', static fn (...$args) => in_array(null, $args, true) ? null : max($args));
        DB::connection()->getPdo()->sqliteCreateFunction('LEAST', static fn (...$args) => in_array(null, $args, true) ? null : min($args));
    }
    config([
        'restaurant_v2.enabled' => true,
        'meilisearch_catalog.enabled' => true,
        'meilisearch_catalog.url' => 'http://127.0.0.1:17700',
        'meilisearch_catalog.search_key' => 'test-only',
        'meilisearch_catalog.indexes.meals' => 'poc_meals',
        'meilisearch_catalog.indexes.restaurants' => 'poc_restaurants',
        'meilisearch_catalog.semantic_ratio' => 0.3,
        'services.dallelni_search.meal_index_enabled' => false,
    ]);
});

function fakeV2IndexedText(array $mealIds, array $restaurantIds = []): void
{
    $hits = static fn (array $ids): array => ['hits'=>array_map(fn ($id)=>[
        'id'=>$id,'_rankingScore'=>0.98,'_rankingScoreDetails'=>['words'=>['score'=>1]],
    ],$ids)];
    Http::fake([
        'http://127.0.0.1:17700/indexes/poc_meals/search'=>Http::response($hits($mealIds)),
        'http://127.0.0.1:17700/indexes/poc_restaurants/search'=>Http::response($hits($restaurantIds)),
        'http://127.0.0.1:17700/multi-search'=>Http::response(['results'=>[
            ['indexUid'=>'poc_meals']+$hits($mealIds),
            ['indexUid'=>'poc_restaurants']+$hits($restaurantIds),
        ]]),
    ]);
}

it('uses the indexed dish candidates but enforces current merchant scope, eligibility and effective price', function (): void {
    $merchant=Restaurant::factory()->create(['is_active'=>true,'suspension_until'=>null]);
    $foreignMerchant=Restaurant::factory()->create(['is_active'=>true,'suspension_until'=>null]);
    $category=CategoryFactory::new()->create(['restaurant_id'=>$merchant->id,'is_active'=>true]);
    $common=['restaurant_id'=>$merchant->id,'category_id'=>$category->id,'name'=>'Catalog dish','price'=>10,'is_available'=>true,'catalog_role'=>'independent'];
    $good=ProductFactory::new()->create($common);
    $expensive=ProductFactory::new()->create(array_replace($common,['price'=>100]));
    $unavailable=ProductFactory::new()->create(array_replace($common,['is_available'=>false,'unavailable_until'=>null]));
    $foreign=ProductFactory::new()->create(['restaurant_id'=>$foreignMerchant->id,'name'=>'Foreign dish','price'=>10,'is_available'=>true]);
    fakeV2IndexedText([$foreign->id,$expensive->id,$unavailable->id,$good->id]);
    $r=$this->getJson('/api/v2/user/restaurants/search?'.http_build_query(['q'=>'not-a-sql-match','scope'=>'dishes','restaurantId'=>$merchant->id,'maxPrice'=>20]));
    $r->assertOk()->assertJsonPath('meta.total',1);
    expect(array_column($r->json('data'),'id'))->toBe([$good->id]);
    Http::assertSentCount(1);
    Http::assertSent(fn ($request)=>$request['limit']===1000&&!isset($request['hybrid'])&&in_array('restaurant_id = '.$merchant->id,$request['filter'],true));
});

it('combines direct merchant matches and eligible meal matches without leaking inactive merchants', function (): void {
    $direct=Restaurant::factory()->create(['name'=>'Direct merchant','is_active'=>true,'suspension_until'=>null]);
    $viaMeal=Restaurant::factory()->create(['name'=>'Via meal','is_active'=>true,'suspension_until'=>null]);
    $inactive=Restaurant::factory()->create(['is_active'=>false]);
    $meal=ProductFactory::new()->create(['restaurant_id'=>$viaMeal->id,'name'=>'Unrelated wording','is_available'=>true,'catalog_role'=>'independent']);
    fakeV2IndexedText([$meal->id],[$inactive->id,$direct->id]);
    $r=$this->getJson('/api/v2/user/restaurants/search?q=indextest&scope=all')->assertOk();
    $ids=array_column($r->json('data.restaurants.items'),'id');
    sort($ids);$expected=[$direct->id,$viaMeal->id];sort($expected);
    expect($ids)->toBe($expected)->and(array_column($r->json('data.dishes.items'),'id'))->toBe([$meal->id]);
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/multi-search')
        && array_column($request['queries'], 'indexUid') === ['poc_meals', 'poc_restaurants']
        && count(array_filter($request['queries'], fn ($query) => isset($query['hybrid']))) === 0);
});

it('keeps a stable V2 relevance window across pages and honors explicit price order', function (): void {
    $merchant=Restaurant::factory()->create(['is_active'=>true,'suspension_until'=>null]);
    $common=['restaurant_id'=>$merchant->id,'name'=>'Catalog dish','is_available'=>true,'catalog_role'=>'independent'];
    $ids=[];
    foreach([30,10,20] as $price)$ids[]=ProductFactory::new()->create($common+['price'=>$price])->id;
    fakeV2IndexedText($ids);
    $path='/api/v2/user/restaurants/search?q=indextest&scope=dishes&perPage=2';
    $a=$this->getJson($path.'&dishPage=1')->assertOk()->assertJsonPath('meta.total',3)->assertJsonPath('meta.lastPage',2);
    $b=$this->getJson($path.'&dishPage=2')->assertOk()->assertJsonPath('meta.total',3);
    expect(array_merge(array_column($a->json('data'),'id'),array_column($b->json('data'),'id')))->toBe($ids);
    $c=$this->getJson($path.'&sort=price_asc')->assertOk();
    expect(array_column($c->json('data'),'id'))->toBe([$ids[1],$ids[2]]);
});

it('uses SQL fallback for a failed provider but not a successful empty result', function (): void {
    $merchant=Restaurant::factory()->create(['is_active'=>true,'suspension_until'=>null]);
    $meal=ProductFactory::new()->create(['restaurant_id'=>$merchant->id,'name'=>'Unique chicken','is_available'=>true,'catalog_role'=>'independent']);
    $path='/api/v2/user/restaurants/search?q=Unique%20chicken&scope=dishes';
    Http::fake(['http://127.0.0.1:17700/indexes/poc_meals/search'=>Http::sequence()->push(['message'=>'unavailable'],503)->push(['hits'=>[]])]);
    $r=$this->getJson($path)->assertOk();
    expect(array_column($r->json('data'),'id'))->toBe([$meal->id]);
    $this->getJson($path)->assertOk()->assertJsonPath('meta.total',0);
});

it('does not invoke the engine for unfiltered browse or when the local adapter is disabled', function (): void {
    $merchant=Restaurant::factory()->create(['is_active'=>true,'suspension_until'=>null]);
    $meal=ProductFactory::new()->create(['restaurant_id'=>$merchant->id,'name'=>'Unique chicken','is_available'=>true,'catalog_role'=>'independent']);
    Http::fake();
    $this->getJson('/api/v2/user/restaurants/search?scope=dishes')->assertOk();
    config(['meilisearch_catalog.enabled'=>false]);
    $r=$this->getJson('/api/v2/user/restaurants/search?q=Unique%20chicken&scope=dishes')->assertOk();
    expect(array_column($r->json('data'),'id'))->toBe([$meal->id]);
    Http::assertNothingSent();
});

it('normalizes bounded Latin and Arabizi food tokens while retaining every translated name constraint', function (): void {
    $r=Restaurant::factory()->create(['is_active'=>true,'suspension_until'=>null]);
    $category=CategoryFactory::new()->create(['restaurant_id'=>$r->id,'is_active'=>true]);
    $base=['restaurant_id'=>$r->id,'category_id'=>$category->id,'catalog_role'=>'independent','is_available'=>true,'price'=>30];
    $tawook=ProductFactory::new()->create($base+['name'=>'شيش طاووق']);
    $aleppo=ProductFactory::new()->create($base+['name'=>'كباب حلبي']);
    $other=ProductFactory::new()->create($base+['name'=>'كباب إيراني']);
    $chicken=ProductFactory::new()->create($base+['name'=>'سندويش شاورما دجاج']);
    $beef=ProductFactory::new()->create($base+['name'=>'سندويش شاورما لحم']);
    fakeV2IndexedText([$other->id,$beef->id,$aleppo->id,$chicken->id,$tawook->id]);
    foreach(['sheesh tawouk'=>$tawook,'kebab 7alaby'=>$aleppo,'shawarma جاج'=>$chicken] as $query=>$expected){
        $this->getJson('/api/v2/user/restaurants/search?scope=dishes&q='.rawurlencode($query))
            ->assertOk()->assertJsonCount(1,'data')->assertJsonPath('data.0.id',$expected->id);
    }
    Http::assertSent(fn($r)=>$r['q']==='كباب حلبي');
});

it('does not partially translate unknown qualifiers, merchant scope or flag-off search', function (): void {
    $normalize=\Modules\User\Services\RestaurantFoodSearchNormalizer::class;
    expect($normalize::transliteratedDishTerms('kebab mystery'))->toBeNull()
        ->and($normalize::transliteratedDishTerms('kebab 55'))->toBeNull()
        ->and($normalize::transliteratedDishTerms('شيش طاووق'))->toBeNull();
    fakeV2IndexedText([],[]);
    $this->getJson('/api/v2/user/restaurants/search?scope=restaurants&q=kebab%207alabi')->assertOk();
    Http::assertSent(fn($r)=>collect($r['queries'])->contains(fn($q)=>$q['q']==='kebab 7alabi'));
    config(['meilisearch_catalog.enabled'=>false]);
    $this->getJson('/api/v2/user/restaurants/search?scope=dishes&q=kebab%207alabi')->assertOk()->assertJsonCount(0,'data');
});

it('uses whole-word dialect aliases for typed dish names without broadening unknown qualifiers', function (): void {
    $r=Restaurant::factory()->create(['is_active'=>true,'suspension_until'=>null]);
    $base=['restaurant_id'=>$r->id,'catalog_role'=>'independent','is_available'=>true,'price'=>30];
    $eggplant=ProductFactory::new()->create($base+['name'=>'متبل باذنجان']);
    $chicken=ProductFactory::new()->create($base+['name'=>'شاورما دجاج']);
    $wrong=ProductFactory::new()->create($base+['name'=>'شاورما لحم']);
    fakeV2IndexedText([$wrong->id,$chicken->id,$eggplant->id]);
    foreach(['motabbal بتنجان'=>$eggplant,'متبل بتنجان'=>$eggplant,'شاورما جاج'=>$chicken] as $q=>$p){
        $this->getJson('/api/v2/user/restaurants/search?scope=dishes&q='.rawurlencode($q))
            ->assertOk()->assertJsonCount(1,'data')->assertJsonPath('data.0.id',$p->id);
    }
    $this->getJson('/api/v2/user/restaurants/search?scope=dishes&q='.rawurlencode('شاورما جاج بالاناناس'))->assertOk()->assertJsonCount(0,'data');
});
