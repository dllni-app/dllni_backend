<?php

declare(strict_types=1);

use App\Services\Search\OllamaRestaurantRanker;
use Database\Factories\CategoryFactory;
use Database\Factories\ProductFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Modules\Resturants\Models\FoodDiscoveryCategory;
use Modules\Resturants\Models\Restaurant;
use Modules\User\Services\RestaurantDescriptiveSearch;
use Modules\User\Services\SmartSearchIntentService;

beforeEach(function (): void {
    if (DB::connection()->getDriverName() === 'sqlite') {
        DB::connection()->getPdo()->sqliteCreateFunction('GREATEST', static fn (...$args) => in_array(null, $args, true) ? null : max($args));
        DB::connection()->getPdo()->sqliteCreateFunction('LEAST', static fn (...$args) => in_array(null, $args, true) ? null : min($args));
    }
    config([
        'restaurant_v2.enabled'=>true,
        'local_restaurant_intent.enabled'=>true,
        'local_restaurant_intent.url'=>'http://127.0.0.1:11435',
        'local_restaurant_intent.model'=>'qwen3:4b-q4_K_M',
        'local_restaurant_intent.timeout'=>2,
        'meilisearch_catalog.enabled'=>true,
        'meilisearch_catalog.url'=>'http://127.0.0.1:17700',
        'meilisearch_catalog.search_key'=>'test-only',
        'meilisearch_catalog.indexes.meals'=>'poc_meals',
        'meilisearch_catalog.indexes.restaurants'=>'poc_restaurants',
        'services.dallelni_search.meal_index_enabled'=>false,
    ]);
});

function localRankResponse(array $payload, array $overrides=[]): array
{
    return array_replace([
        'model'=>'qwen3:4b-q4_K_M','done'=>true,'done_reason'=>'stop',
        'message'=>['role'=>'assistant','content'=>json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)],
    ],$overrides);
}

function localRankFixtures(string $family='shawarma',string $name='شاورما'): array
{
    $r=Restaurant::factory()->create(['is_active'=>true,'suspension_until'=>null]);
    $c=CategoryFactory::new()->create(['restaurant_id'=>$r->id,'is_active'=>true]);
    $f=FoodDiscoveryCategory::query()->updateOrCreate(['slug'=>$family],['name_ar'=>$name,'name_en'=>$family,'is_active'=>true,'sort_order'=>1,'aliases'=>[]]);
    return [
        'restaurant_id'=>$r->id,'category_id'=>$c->id,'primary_food_category_id'=>$f->id,
        'classification_status'=>'reviewed','catalog_role'=>'independent',
        'product_kind'=>'main_dish','item_type'=>'meal','is_available'=>true,
        'price'=>10,'description'=>'','search_tags'=>[],'servings'=>2,
    ];
}

function localRankHits(array $ids): array
{
    return ['hits'=>array_map(fn ($id)=>['id'=>$id,'_rankingScore'=>0.98,'_rankingScoreDetails'=>['words'=>['score'=>1]]],$ids)];
}

function localRankCandidates(): array
{
    return [
        ['id'=>81,'name'=>'متبل باذنجان','description'=>'باذنجان مهروس مع طحينة'],
        ['id'=>93,'name'=>'متبل باذنجان بالليمون','description'=>'باذنجان مهروس مع طحينة وليمون'],
    ];
}

function localRankMulti(array $ids): array
{
    return ['results'=>[
        ['indexUid'=>'poc_meals']+localRankHits($ids),
        ['indexUid'=>'poc_meals']+localRankHits($ids),
    ]];
}

it('uses non-thinking schema-constrained positions and caches a successful identical snapshot',function():void{
    Http::fake(['http://127.0.0.1:11435/api/chat'=>Http::response(localRankResponse(['positions'=>[2,1]]))]);
    $ranker=app(OllamaRestaurantRanker::class);
    expect($ranker->rank('صحن بتنجان مهروس مع طحينة',localRankCandidates()))->toBe([93,81]);
    expect($ranker->rank('صحن بتنجان مهروس مع طحينة',localRankCandidates()))->toBe([93,81]);
    Http::assertSentCount(1);
    Http::assertSent(function($r){
        $input=json_decode($r['messages'][1]['content'],true,512,JSON_THROW_ON_ERROR);
        return $r->url()==='http://127.0.0.1:11435/api/chat'
            && $r['think']===false && $r['stream']===false && $r['options']['num_ctx']===2048
            && $r['format']['additionalProperties']===false
            && $r['format']['required']===['positions']
            && array_keys($input['menu'][0])===['position','name','description']
            && array_column($input['menu'],'position')===[1,2];
    });
});

it('rejects invalid rank results without contacting a cloud provider',function(string $fault):void{
    $response=match($fault){
        'missing'=>localRankResponse([]),
        'extra'=>localRankResponse(['positions'=>[1],'price'=>100]),
        'wrong_type'=>localRankResponse(['positions'=>['1']]),
        'wrong_model'=>localRankResponse(['positions'=>[1]],['model'=>'unexpected']),
        'truncated'=>localRankResponse(['positions'=>[1]],['done_reason'=>'length']),
        'bad_json'=>localRankResponse([],['message'=>['content'=>'not JSON']]),
        'out_of_range'=>localRankResponse(['positions'=>[3]]),
        'duplicate'=>localRankResponse(['positions'=>[1,1]]),
        'negative'=>localRankResponse(['positions'=>[0]]),
    };
    Http::fake(['http://127.0.0.1:11435/api/chat'=>Http::response($response)]);
    expect(app(OllamaRestaurantRanker::class)->rank('صحن بتنجان مهروس مع طحينة',localRankCandidates()))->toBeNull();
    Http::assertSentCount(1);
})->with(['missing','extra','wrong_type','wrong_model','truncated','bad_json','out_of_range','duplicate','negative']);

it('rejects a non-loopback endpoint without making a request',function():void{
    config(['local_restaurant_intent.url'=>'https://external.test']);
    Http::fake();
    expect(app(OllamaRestaurantRanker::class)->rank('صحن بتنجان مهروس مع طحينة',localRankCandidates()))->toBeNull();
    Http::assertNothingSent();
});

it('uses only deterministic interpretation for the local experiment',function():void{
    Http::fake();
    $out=app(SmartSearchIntentService::class)->interpret('restaurant','بدي شاورما جاج','ar',allowLocalRestaurant:true);
    expect($out['source'])->toBe('fallback')->and($out['goal'])->toBe('find_food')
        ->and($out['searchText'])->toBe('بدي شاورما جاج')->and($out['maxPrice'])->toBeNull()
        ->and($out['excludedAttributes'])->toBe([])->and($out['excludedItemTypes'])->toBe([]);
    Http::assertNothingSent();
});

it('preserves explicit protein presentation budget and serving constraints without model calls',function():void{
    $base=localRankFixtures();
    $good=ProductFactory::new()->create(array_replace($base,['name'=>'وجبة شاورما دجاج لشخصين','price'=>30]));
    ProductFactory::new()->create(array_replace($base,['name'=>'سندويش شاورما دجاج','item_type'=>'sandwich']));
    ProductFactory::new()->create(array_replace($base,['name'=>'وجبة شاورما لحم']));
    ProductFactory::new()->create(array_replace($base,['name'=>'وجبة شاورما دجاج غالية','price'=>80]));
    ProductFactory::new()->create(array_replace($base,['name'=>'وجبة شاورما دجاج فردية','servings'=>1]));
    Http::fake();
    $r=$this->postJson('/api/v2/user/restaurants/search/smart',['q'=>'بدي وجبة شاورما جاج لشخصين تحت ٥٠ مو سندويشة','scope'=>'dishes','perPage'=>50])
        ->assertOk()->assertJsonPath('interpretation.source','fallback')->assertJsonPath('interpretation.requiredAttribute','دجاج')
        ->assertJsonPath('interpretation.servings',2);
    expect((float)$r->json('interpretation.maxPrice'))->toBe(50.0);
    expect(array_column($r->json('data'),'id'))->toBe([$good->id]);
    Http::assertNothingSent();
});

it('does not reinterpret a negated protein as a positive preference',function():void{
    $base=localRankFixtures();
    $good=ProductFactory::new()->create(array_replace($base,['name'=>'وجبة شاورما دجاج']));
    ProductFactory::new()->create(array_replace($base,['name'=>'وجبة شاورما لحم']));
    Http::fake();
    $r=$this->postJson('/api/v2/user/restaurants/search/smart',['q'=>'شاورما مو لحمة','scope'=>'dishes'])->assertOk()->assertJsonPath('interpretation.requiredAttribute',null);
    expect(array_column($r->json('data'),'id'))->toBe([$good->id]);
    Http::assertNothingSent();
});

it('requires both explicitly excluded ingredients to be verified on the meal',function():void{
    $base=localRankFixtures();
    $good=ProductFactory::new()->create(array_replace($base,['name'=>'وجبة شاورما','ingredient_exclusions'=>['بصل','ثوم']]));
    ProductFactory::new()->create(array_replace($base,['name'=>'وجبة شاورما أخرى','ingredient_exclusions'=>['بصل']]));
    ProductFactory::new()->create(array_replace($base,['name'=>'وجبة شاورما غير مراجعة','classification_status'=>'pending','ingredient_exclusions'=>['بصل','ثوم']]));
    Http::fake();
    $r=$this->postJson('/api/v2/user/restaurants/search/smart',['q'=>'بدي شاورما بدون بصل وثوم','scope'=>'dishes'])->assertOk();
    expect($r->json('interpretation.ingredientExclusions'))->toBe(['بصل','ثوم'])
        ->and(array_column($r->json('data'),'id'))->toBe([$good->id]);
    Http::assertNothingSent();
});

it('keeps specific named dishes on the strict path',function():void{
    $base=localRankFixtures('grill','مشاوي');
    $good=ProductFactory::new()->create(array_replace($base,['name'=>'كباب حلبي بالكرز']));
    $wrong=ProductFactory::new()->create(array_replace($base,['name'=>'كباب حلبي مشوي']));
    Http::fake(['http://127.0.0.1:17700/indexes/poc_meals/search'=>Http::response(localRankHits([$wrong->id,$good->id]))]);
    $r=$this->postJson('/api/v2/user/restaurants/search/smart',['q'=>'بدي كباب حلبي بالكرز','scope'=>'dishes'])->assertOk();
    expect(array_column($r->json('data'),'id'))->toBe([$good->id]);
    Http::assertSentCount(1);
    Http::assertNotSent(fn($r)=>str_contains($r->url(),':11435'));
});

it('recovers an exact normalized name after an empty native result without returning unrelated dishes',function():void{
    $base=localRankFixtures('desserts','حلويات');
    $good=ProductFactory::new()->create(array_replace($base,['name'=>'كنافة بالجبنة','item_type'=>'dessert']));
    ProductFactory::new()->create(array_replace($base,['name'=>'كنافة بالقشطة','item_type'=>'dessert']));
    Http::fake(['http://127.0.0.1:17700/indexes/poc_meals/search'=>Http::response(['hits'=>[]])]);
    $r=$this->postJson('/api/v2/user/restaurants/search/smart',['q'=>'بدي كنافه بالجبنه','scope'=>'dishes'])->assertOk();
    expect(array_column($r->json('data'),'id'))->toBe([$good->id]);
    Http::assertNotSent(fn($r)=>str_contains($r->url(),':11435'));
});

it('rejects unrelated or unavailable named requests without local inference',function(string $query):void{
    $base=localRankFixtures();
    $unrelated=ProductFactory::new()->create(array_replace($base,['name'=>'وجبة شاورما']));
    Http::fake(['http://127.0.0.1:17700/multi-search'=>Http::response(['results'=>[
        ['indexUid'=>'poc_meals']+localRankHits([$unrelated->id]),
        ['indexUid'=>'poc_restaurants']+localRankHits([]),
    ]])]);
    $this->postJson('/api/v2/user/restaurants/search/smart',['q'=>$query,'scope'=>'all'])->assertOk()
        ->assertJsonCount(0,'data.restaurants.items')->assertJsonCount(0,'data.dishes.items')->assertJsonPath('interpretation.source','fallback');
    Http::assertNotSent(fn($r)=>str_contains($r->url(),':11435'));
})->with(['بدي تصليح براد','بدي كبة لبنية']);

it('ranks only current eligible menu candidates and preserves rank and pagination',function():void{
    $base=localRankFixtures('sides','مقبلات');
    $fields=['name'=>'متبل باذنجان','description'=>'باذنجان مهروس مع طحينة','price'=>30,'servings'=>2];
    $good=ProductFactory::new()->create(array_replace($base,$fields));
    $other=ProductFactory::new()->create(array_replace($base,$fields,['name'=>'متبل باذنجان بالليمون','price'=>40]));
    $costly=ProductFactory::new()->create(array_replace($base,$fields,['name'=>'متبل مرتفع السعر','price'=>80]));
    $unavailable=ProductFactory::new()->create(array_replace($base,$fields,['name'=>'متبل غير متوفر','is_available'=>false]));
    $unrelated=ProductFactory::new()->create(array_replace($base,['name'=>'قهوة','description'=>'قهوة ساخنة']));
    $foreign=ProductFactory::new()->create(array_replace(localRankFixtures('sides','مقبلات'),$fields,['name'=>'متبل مطعم آخر']));
    $individual=ProductFactory::new()->create(array_replace($base,$fields,['name'=>'متبل فردي','servings'=>1]));
    $ids=[$costly->id,$unavailable->id,$foreign->id,$individual->id,$unrelated->id,$good->id,$other->id];
    Http::fake([
        'http://127.0.0.1:17700/multi-search'=>Http::response(localRankMulti($ids)),
        'http://127.0.0.1:11435/api/chat'=>Http::response(localRankResponse(['positions'=>[2,1]])),
    ]);
    $params=['q'=>'بدي صحن بتنجان مهروس مع طحينة لشخصين تحت ٥٠','scope'=>'dishes','restaurantId'=>$base['restaurant_id'],'perPage'=>1];
    $a=$this->postJson('/api/v2/user/restaurants/search/smart',$params+['dishPage'=>1])->assertOk()->assertJsonPath('interpretation.source','ollama');
    $b=$this->postJson('/api/v2/user/restaurants/search/smart',$params+['dishPage'=>2])->assertOk()->assertJsonPath('interpretation.source','ollama');
    expect(array_column($a->json('data'),'id'))->toBe([$other->id])
        ->and(array_column($b->json('data'),'id'))->toBe([$good->id])
        ->and($a->json('meta.total'))->toBe(2)->and($b->json('meta.total'))->toBe(2);
    Http::assertSent(fn($r)=>str_ends_with($r->url(),'/api/chat')&&array_column(json_decode($r['messages'][1]['content'],true)['menu'],'name')===[$good->name,$other->name]);
    Http::assertSentCount(3);
});

it('abstains when there is no independent menu-text evidence',function():void{
    $base=localRankFixtures('sides','مقبلات');
    $bad=ProductFactory::new()->create(array_replace($base,['name'=>'حمص بالطحينة','description'=>'حمص وطحينة وزيت الزيتون']));
    Http::fake(['http://127.0.0.1:17700/multi-search'=>Http::response(localRankMulti([$bad->id]))]);
    $this->postJson('/api/v2/user/restaurants/search/smart',['q'=>'بدي حبوب حمص مطحونة ومقلية على شكل اقراص','scope'=>'dishes'])->assertOk()
        ->assertJsonCount(0,'data')->assertJsonPath('interpretation.source','fallback');
    Http::assertSentCount(1);
});

it('honors an empty model selection for both dishes and restaurants',function():void{
    $base=localRankFixtures('sides','مقبلات');
    $p=ProductFactory::new()->create(array_replace($base,['name'=>'متبل باذنجان','description'=>'باذنجان مهروس مع طحينة']));
    Http::fake([
        'http://127.0.0.1:17700/multi-search'=>Http::response(localRankMulti([$p->id])),
        'http://127.0.0.1:11435/api/chat'=>Http::response(localRankResponse(['positions'=>[]])),
    ]);
    $this->postJson('/api/v2/user/restaurants/search/smart',['q'=>'بدي صحن بتنجان مهروس مع طحينة','scope'=>'all'])->assertOk()
        ->assertJsonCount(0,'data.dishes.items')->assertJsonCount(0,'data.restaurants.items')->assertJsonPath('interpretation.source','ollama');
    Http::assertSentCount(2);
});

it('falls back to strict text after model failure instead of exposing raw semantic candidates',function():void{
    $base=localRankFixtures('sides','مقبلات');
    $p=ProductFactory::new()->create(array_replace($base,['name'=>'متبل باذنجان','description'=>'باذنجان مهروس مع طحينة']));
    Http::fake([
        'http://127.0.0.1:17700/multi-search'=>Http::response(localRankMulti([$p->id])),
        'http://127.0.0.1:11435/api/chat'=>Http::response(['error'=>'offline'],503),
        'http://127.0.0.1:17700/indexes/poc_meals/search'=>Http::response(localRankHits([$p->id])),
    ]);
    $this->postJson('/api/v2/user/restaurants/search/smart',['q'=>'بدي صحن بتنجان مهروس مع طحينة','scope'=>'dishes'])->assertOk()
        ->assertJsonCount(0,'data')->assertJsonPath('interpretation.source','fallback');
    Http::assertSentCount(3);
});

it('never runs local model inference for regular GET text search',function():void{
    Http::fake(['http://127.0.0.1:17700/indexes/poc_meals/search'=>Http::response(['hits'=>[]])]);
    $this->getJson('/api/v2/user/restaurants/search?q=shawarma&scope=dishes')->assertOk();
    Http::assertSentCount(1);
    Http::assertNotSent(fn($r)=>str_contains($r->url(),':11435'));
});

it('distinguishes descriptive phrases from unavailable named dishes with a modifier',function():void{
    expect(RestaurantDescriptiveSearch::matches('بدي شي كبه لبنيه مشويه'))->toBeFalse()
        ->and(RestaurantDescriptiveSearch::matches('بدي صحن كبه لبنيه مشويه'))->toBeFalse()
        ->and(RestaurantDescriptiveSearch::matches('شي مشوي عالفحم'))->toBeTrue()
        ->and(RestaurantDescriptiveSearch::matches('بدي صحن بتنجان مهروس مع طحينه'))->toBeTrue()
        ->and(RestaurantDescriptiveSearch::matches('حلا فيه جبنه وقطر'))->toBeTrue();
    $terms=RestaurantDescriptiveSearch::terms('شي مشوي عالفحم');
    expect(RestaurantDescriptiveSearch::evidence($terms,'دجاج مشوي','دجاج على الفحم'))->toBe(2)
        ->and(RestaurantDescriptiveSearch::evidence($terms,'دجاج مشوي','وجبة ساخنة'))->toBe(0);
});


it('removes a conversational Syrian introduction without broadening the named dish',function():void{
    $base=localRankFixtures('desserts','حلويات');
    $good=ProductFactory::new()->create(array_replace($base,['name'=>'معمول بالتمر']));
    $wrong=ProductFactory::new()->create(array_replace($base,['name'=>'معمول بالفستق']));
    Http::fake(['http://127.0.0.1:17700/indexes/poc_meals/search'=>Http::response(localRankHits([$wrong->id,$good->id]))]);
    $this->postJson('/api/v2/user/restaurants/search/smart',['q'=>'معلم بدنا معمول بالتمر','scope'=>'dishes'])->assertOk()
        ->assertJsonPath('interpretation.source','fallback')->assertJsonPath('data.0.id',$good->id)->assertJsonCount(1,'data');
    Http::assertSentCount(1);
});

it('preserves the reviewed category when ranking a descriptive request',function():void{
    $base=localRankFixtures('drinks','مشروبات');
    // Match the reviewed canonical alias present in the actual local catalog.
    FoodDiscoveryCategory::query()->whereKey($base['primary_food_category_id'])->update(['aliases'=>['مشروب']]);
    $good=ProductFactory::new()->create(array_replace($base,['name'=>'مشروب غازي','description'=>'مشروب غازي بارد','item_type'=>'drink']));
    $wrong=ProductFactory::new()->create(array_replace(localRankFixtures('sides','مقبلات'),['name'=>'طبق آخر','description'=>'مشروب غازي بارد']));
    Http::fake([
        'http://127.0.0.1:17700/multi-search'=>Http::response(localRankMulti([$wrong->id,$good->id])),
        'http://127.0.0.1:11435/api/chat'=>Http::response(localRankResponse(['positions'=>[1]])),
    ]);
    $r=$this->postJson('/api/v2/user/restaurants/search/smart',['q'=>'مشروب بارد غازي','scope'=>'all'])->assertOk();
    $r->assertJsonPath('interpretation.source','ollama')->assertJsonCount(1,'data.dishes.items')
        ->assertJsonPath('data.dishes.items.0.id',$good->id)->assertJsonCount(1,'data.restaurants.items')
        ->assertJsonPath('data.restaurants.items.0.id',$base['restaurant_id']);
    Http::assertSent(fn($r)=>str_ends_with($r->url(),'/api/chat')&&array_column(json_decode($r['messages'][1]['content'],true)['menu'],'name')===[$good->name]);
});

it('does not rank a weaker partial ingredient match ahead of a stronger supported dish',function():void{
    $base=localRankFixtures('breakfast','فطور');
    $good=ProductFactory::new()->create(array_replace($base,['name'=>'شكشوكة','description'=>'بيض مطهو مع طماطم وفليفلة']));
    $weak=ProductFactory::new()->create(array_replace($base,['name'=>'خضار','description'=>'طماطم وفليفلة']));
    Http::fake([
        'http://127.0.0.1:17700/multi-search'=>Http::response(localRankMulti([$weak->id,$good->id])),
        'http://127.0.0.1:11435/api/chat'=>Http::response(localRankResponse(['positions'=>[1]])),
    ]);
    $this->postJson('/api/v2/user/restaurants/search/smart',['q'=>'شي فيه بيض وبندورة وفليفلة','scope'=>'dishes'])->assertOk()
        ->assertJsonPath('data.0.id',$good->id)->assertJsonCount(1,'data');
    Http::assertSent(fn($r)=>str_ends_with($r->url(),'/api/chat')&&array_column(json_decode($r['messages'][1]['content'],true)['menu'],'name')===[$good->name]);
});

it('revalidates the current price after model ranking before returning dishes or merchants',function():void{
    $base=localRankFixtures('sides','مقبلات');
    $p=ProductFactory::new()->create(array_replace($base,['name'=>'متبل باذنجان','description'=>'باذنجان مهروس مع طحينة','price'=>30]));
    Http::fake([
        'http://127.0.0.1:17700/multi-search'=>Http::response(localRankMulti([$p->id])),
        'http://127.0.0.1:11435/api/chat'=>function()use($p){
            DB::table('products')->where('id',$p->id)->update(['price'=>80]);
            return Http::response(localRankResponse(['positions'=>[1]]));
        },
    ]);
    $this->postJson('/api/v2/user/restaurants/search/smart',['q'=>'بدي صحن بتنجان مهروس مع طحينة تحت ٥٠','scope'=>'all'])->assertOk()
        ->assertJsonCount(0,'data.dishes.items')->assertJsonCount(0,'data.restaurants.items')
        ->assertJsonPath('interpretation.source','ollama');
    Http::assertSentCount(2);
});

it('normalizes ordinary Syrian rice and ghee word variants without substituting another dish',function():void{
    $base=localRankFixtures('sides','مقبلات');
    $rice=ProductFactory::new()->create(array_replace($base,['name'=>'أرز بالشعيرية']));
    $other=ProductFactory::new()->create(array_replace($base,['name'=>'أرز بالدجاج']));
    $fatteh=ProductFactory::new()->create(array_replace($base,['name'=>'فتة حمص بالسمن']));
    $plain=ProductFactory::new()->create(array_replace($base,['name'=>'فتة حمص بالزيت']));
    Http::fake(['http://127.0.0.1:17700/indexes/poc_meals/search'=>Http::response(localRankHits([$other->id,$plain->id,$rice->id,$fatteh->id]))]);
    $this->postJson('/api/v2/user/restaurants/search/smart',['q'=>'لو سمحت رز بالشعريه','scope'=>'dishes'])->assertOk()
        ->assertJsonPath('data.0.id',$rice->id)->assertJsonCount(1,'data');
    $this->postJson('/api/v2/user/restaurants/search/smart',['q'=>'بدي فتة حمص بالسمنة','scope'=>'dishes'])->assertOk()
        ->assertJsonPath('data.0.id',$fatteh->id)->assertJsonCount(1,'data');
    Http::assertNotSent(fn($r)=>str_ends_with($r->url(),'/api/chat'));
});

it('uses explicit spoken serving counts instead of guessing a family portion',function():void{
    $base=localRankFixtures('shawarma','شاورما');
    $good=ProductFactory::new()->create(array_replace($base,['name'=>'وجبة شاورما لحم عائلية','item_type'=>'family_meal','servings'=>4]));
    $small=ProductFactory::new()->create(array_replace($base,['name'=>'وجبة شاورما لحم عائلية','item_type'=>'family_meal','servings'=>3]));
    $unknown=ProductFactory::new()->create(array_replace($base,['name'=>'وجبة شاورما لحم عائلية','item_type'=>'family_meal','servings'=>null]));
    Http::fake(['http://127.0.0.1:17700/indexes/poc_meals/search'=>Http::response(localRankHits([$small->id,$unknown->id,$good->id]))]);
    $this->postJson('/api/v2/user/restaurants/search/smart',['q'=>'بدي وجبة شاورما لحم عائلية لأربعة أشخاص','scope'=>'dishes'])->assertOk()
        ->assertJsonPath('interpretation.servings',4)->assertJsonPath('data.0.id',$good->id)->assertJsonCount(1,'data');
    $this->postJson('/api/v2/user/restaurants/search/smart',['q'=>'بدي شاورما لحم لتسع أشخاص','scope'=>'dishes'])->assertOk()
        ->assertJsonPath('interpretation.servings',9)->assertJsonCount(0,'data');
    Http::assertNotSent(fn($r)=>str_ends_with($r->url(),'/api/chat'));
});

it('does not interpret a number of pieces as servings',function():void{
    $base=localRankFixtures('sides','مقبلات');
    $p=ProductFactory::new()->create(array_replace($base,['name'=>'طبق جبنة','description'=>'جبنة وخبز محمص','servings'=>null]));
    Http::fake([
        'http://127.0.0.1:17700/multi-search'=>Http::response(localRankMulti([$p->id])),
        'http://127.0.0.1:11435/api/chat'=>Http::response(localRankResponse(['positions'=>[1]])),
    ]);
    $this->postJson('/api/v2/user/restaurants/search/smart',['q'=>'شي فيه ثلاث قطع جبنة وخبز محمص','scope'=>'dishes'])->assertOk()
        ->assertJsonPath('interpretation.servings',null);
});

it('allows the console-only ablation to reuse eligible candidates and final hydration without AI',function():void{
    config(['local_restaurant_intent.enabled'=>false]);
    $base=localRankFixtures('sides','مقبلات');
    $good=ProductFactory::new()->create(array_replace($base,['name'=>'متبل باذنجان','description'=>'باذنجان مهروس مع طحينة','price'=>30]));
    $expensive=ProductFactory::new()->create(array_replace($base,['name'=>'متبل باذنجان','description'=>'باذنجان مهروس مع طحينة','price'=>80]));
    $captured=[];
    app()->instance('qa.restaurant.descriptive_observer',function($query,$trace)use(&$captured){
        $captured=$trace;
        return true;
    });
    Http::fake(['http://127.0.0.1:17700/multi-search'=>Http::response(localRankMulti([$expensive->id,$good->id]))]);
    try{
        $this->postJson('/api/v2/user/restaurants/search/smart',['q'=>'بدي صحن بتنجان مهروس مع طحينة تحت ٥٠','scope'=>'all'])->assertOk()
            ->assertJsonPath('interpretation.source','fallback')
            ->assertJsonPath('data.dishes.items.0.id',$good->id)
            ->assertJsonCount(1,'data.dishes.items');
        expect(array_column($captured['candidates'],'id'))->toBe([$good->id]);
        Http::assertNotSent(fn($r)=>str_ends_with($r->url(),'/api/chat'));
    }finally{app()->forgetInstance('qa.restaurant.descriptive_observer');}
});

it('requires all grounded menu terms for the newly supported protein composition construction',function():void{
    $base=localRankFixtures('grill','مشاوي');
    $good=ProductFactory::new()->create(array_replace($base,['name'=>'كباب بالكرز','description'=>'لحم غنم مع صلصة كرز']));
    $partial=ProductFactory::new()->create(array_replace($base,['name'=>'كباب مشوي','description'=>'لحم غنم مع صلصة طماطم']));
    Http::fake([
        'http://127.0.0.1:17700/multi-search'=>Http::response(localRankMulti([$partial->id,$good->id])),
        'http://127.0.0.1:11435/api/chat'=>Http::response(localRankResponse(['positions'=>[1]])),
    ]);
    $this->postJson('/api/v2/user/restaurants/search/smart',['q'=>'بدي شي من لحم غنم وصلصة كرز','scope'=>'dishes'])->assertOk()
        ->assertJsonCount(1,'data')->assertJsonPath('data.0.id',$good->id);
    $this->postJson('/api/v2/user/restaurants/search/smart',['q'=>'شي من لحم غنم وصلصة توت','scope'=>'dishes'])->assertOk()->assertJsonCount(0,'data');
    Http::assertSentCount(3);
    expect(RestaurantDescriptiveSearch::matches('شي من كبه سفرجليه ولحم'))->toBeFalse();
});

it('handles attached and detached conjunctions and short compositions without allowing partial ingredient matches',function():void{
    $base=localRankFixtures('sides','مقبلات');
    $good=ProductFactory::new()->create(array_replace($base,['name'=>'دجاج بالبرتقال','description'=>'دجاج مع صوص برتقال']));
    $wrong=ProductFactory::new()->create(array_replace($base,['name'=>'دجاج بالليمون','description'=>'دجاج مع صوص ليمون']));
    Http::fake([
        'http://127.0.0.1:17700/multi-search'=>Http::response(localRankMulti([$wrong->id,$good->id])),
        'http://127.0.0.1:11435/api/chat'=>Http::response(localRankResponse(['positions'=>[1]])),
    ]);
    foreach(['شي من جاج وصوص برتقال','شي من دجاج و صوص برتقال','دخيلك شي جواتو جاج وصوص برتقال','شي معمول من دجاج وصوص برتقال'] as $q){
        $this->postJson('/api/v2/user/restaurants/search/smart',['q'=>$q,'scope'=>'dishes'])->assertOk()
            ->assertJsonCount(1,'data')->assertJsonPath('data.0.id',$good->id);
    }
    $this->postJson('/api/v2/user/restaurants/search/smart',['q'=>'شي من جاج وصوص فراولة','scope'=>'dishes'])->assertOk()->assertJsonCount(0,'data');
    expect(RestaurantDescriptiveSearch::matches('شي من كبه سفرجليه ولحم'))->toBeFalse();
});

it('normalizes bounded culinary prepositions without removing the first letter of an ingredient',function():void{
    $terms=RestaurantDescriptiveSearch::terms('جاج وصوص برتقال');
    expect(RestaurantDescriptiveSearch::evidence($terms,'دجاج بصوص البرتقال','قطع دجاج مقرمشة بصوص البرتقال'))->toBe(3)
        ->and(RestaurantDescriptiveSearch::evidence($terms,'دجاج بصوص الليمون','قطع دجاج مقرمشة'))->toBe(2)
        ->and(RestaurantDescriptiveSearch::terms('بصل وبرتقال وبطاطا وبصوص وبطحينة'))->toBe(RestaurantDescriptiveSearch::terms('بصل برتقال بطاطا صوص طحينة'))
        ->and(RestaurantDescriptiveSearch::terms('بصل وبرتقال وبطاطا وبصوص وبطحينة'))->toBe(['بصل','برتقال','بطاطا','صوص','طحين']);
});

it('keeps written Syrian price ceilings authoritative for named and descriptive search',function():void{
    $base=localRankFixtures('falafel','فلافل');
    $good=ProductFactory::new()->create(array_replace($base,['name'=>'سندويش فلافل','item_type'=>'sandwich','price'=>25]));
    $wrong=ProductFactory::new()->create(array_replace($base,['name'=>'سندويش فلافل','item_type'=>'sandwich','price'=>80]));
    Http::fake(['http://127.0.0.1:17700/indexes/poc_meals/search'=>Http::response(localRankHits([$wrong->id,$good->id]))]);
    foreach(['سندويشة فلافل بحدود خمسين ليرة'=>50.0,'سندويشة فلافل سعرها ما يزيد عن تلاتين'=>30.0,'سندويش فلافل لحد ۵۰ ليرة'=>50.0,'سندويش فلافل تحت 50 تحت ثلاثين'=>30.0] as $q=>$price){
        $r=$this->postJson('/api/v2/user/restaurants/search/smart',['q'=>$q,'scope'=>'dishes'])->assertOk()
            ->assertJsonCount(1,'data')->assertJsonPath('data.0.id',$good->id);
        expect((float)$r->json('interpretation.maxPrice'))->toBe($price);
    }
    $this->postJson('/api/v2/user/restaurants/search/smart',['q'=>'سندويش فلافل تحت عشرة ليرات','scope'=>'dishes'])->assertOk()->assertJsonCount(0,'data');
    Http::assertNotSent(fn($r)=>str_ends_with($r->url(),'/api/chat'));
});

it('preserves ingredient exclusions with alternate Syrian negative constructions',function():void{
    $base=localRankFixtures('shawarma','شاورما');
    ProductFactory::new()->create(array_replace($base,['name'=>'شاورما','description'=>'شاورما مع طحينة','ingredient_exclusions'=>[]]));
    Http::fake();
    foreach(['بدي شاورما من غير سمسم','بدي شاورما ما يكون فيها سمسم','شاورما مافيها سمسم'] as $q){
        $this->postJson('/api/v2/user/restaurants/search/smart',['q'=>$q,'scope'=>'dishes'])->assertOk()
            ->assertJsonPath('interpretation.ingredientExclusions.0','سمسم')->assertJsonCount(0,'data');
    }
});

it('uses verified serving counts for person variants and leaves conversational prefixes outside dish names',function():void{
    $base=localRankFixtures('shawarma','شاورما');
    $good=ProductFactory::new()->create(array_replace($base,['name'=>'بوكس شاورما عائلي','item_type'=>'family_meal','servings'=>6]));
    $wrong=ProductFactory::new()->create(array_replace($base,['name'=>'بوكس شاورما عائلي','item_type'=>'family_meal','servings'=>4]));
    Http::fake(['http://127.0.0.1:17700/indexes/poc_meals/search'=>Http::response(localRankHits([$wrong->id,$good->id]))]);
    $this->postJson('/api/v2/user/restaurants/search/smart',['q'=>'اذا بتريد جيبلي بوكس شاورما عائلي يكفي ست نفر','scope'=>'dishes'])->assertOk()
        ->assertJsonPath('interpretation.servings',6)->assertJsonCount(1,'data')->assertJsonPath('data.0.id',$good->id);
    $this->postJson('/api/v2/user/restaurants/search/smart',['q'=>'بدي بوكس شاورما عائلي لتسع نفر','scope'=>'dishes'])->assertOk()
        ->assertJsonPath('interpretation.servings',9)->assertJsonCount(0,'data');
    expect(RestaurantDescriptiveSearch::stripRequestPrefix('يعطيك العافيه جيبلي كباب حلبي بالكرز'))->toBe('كباب حلبي بالكرز')
        ->and(RestaurantDescriptiveSearch::stripRequestPrefix('ودي بشاورما'))->toBe('شاورما')
        ->and(RestaurantDescriptiveSearch::stripRequestPrefix('كباب حلبي بالكرز'))->toBe('كباب حلبي بالكرز');
});
