<?php

declare(strict_types=1);

use App\Services\Search\MeilisearchCatalogGateway;
use App\Services\Search\MeilisearchCatalogProjection;
use App\Services\Search\MeilisearchCatalogReconciler;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Modules\Resturants\Models\Restaurant;

beforeEach(function (): void {
    config([
        'meilisearch_catalog.enabled'=>true,
        'meilisearch_catalog.url'=>'http://127.0.0.1:17700',
        'meilisearch_catalog.search_key'=>'test-only',
        'meilisearch_catalog.write_key'=>'test-only',
        'meilisearch_catalog.indexes.restaurants'=>'poc_reconcile_test_restaurants',
        'services.dallelni_search.meal_index_enabled'=>false,
    ]);
});

it('rejects inconsistent pagination before permitting any index writes', function (): void {
    Http::fake([
        'http://127.0.0.1:17700/indexes/poc_reconcile_test_restaurants/documents*'=>Http::sequence()
            ->push(['results'=>[['id'=>1]],'total'=>2])
            ->push(['results'=>[['id'=>2]],'total'=>3]),
    ]);
    expect(fn()=>app(MeilisearchCatalogReconciler::class)->reconcile('restaurants',true))
        ->toThrow(RuntimeException::class,'Catalog changed while reading index pages');
    Http::assertSentCount(2);
    Http::assertNotSent(fn(Request $r)=>$r->method()!=='GET');
});

it('refuses empty-source deletion even with a valid index response', function (): void {
    Http::fake([
        'http://127.0.0.1:17700/indexes/poc_reconcile_test_restaurants/documents*'=>Http::response(['results'=>[['id'=>123]],'total'=>1]),
    ]);
    expect(fn()=>app(MeilisearchCatalogReconciler::class)->reconcile('restaurants',true))
        ->toThrow(RuntimeException::class,'Refusing to remove an entire nonempty index');
    Http::assertSentCount(1);
});

it('submits the latest canonical value after a source snapshot is overtaken', function (): void {
    $restaurant=Restaurant::factory()->create(['name'=>'Before snapshot','is_active'=>true]);
    $changed=false;
    Restaurant::retrieved(function(Restaurant $model)use($restaurant,&$changed):void{
        if(!$changed && $model->id===$restaurant->id){
            $changed=true;
            DB::table('restaurants')->where('id',$model->id)->update(['name'=>'After snapshot']);
        }
    });
    Http::fake([
        'http://127.0.0.1:17700/indexes/poc_reconcile_test_restaurants/documents'=>Http::response(['taskUid'=>12],202),
        'http://127.0.0.1:17700/indexes/poc_reconcile_test_restaurants/documents?*'=>Http::response(['results'=>[],'total'=>0]),
        'http://127.0.0.1:17700/tasks/12'=>Http::response(['status'=>'succeeded']),
    ]);
    $stats=app(MeilisearchCatalogReconciler::class)->reconcile('restaurants',true);
    expect($changed)->toBeTrue()->and($stats['upsert'])->toBe(1);
    Http::assertSent(fn(Request $r)=>$r->method()==='POST'&&($r->data()[0]['name']??null)==='After snapshot');
});

it('rechecks a newly indexed record that disappears before the write completes', function (): void {
    $gone=Restaurant::factory()->create(['name'=>'Removed during write','is_active'=>true]);
    $retained=Restaurant::factory()->create(['name'=>'Retained during write','is_active'=>true]);
    $submitted=[];
    $deleted=[];
    Http::fake(function(Request $r)use($gone,&$submitted,&$deleted){
        if($r->method()==='GET'&&str_contains($r->url(),'/documents?'))return Http::response(['results'=>[],'total'=>0]);
        if($r->method()==='POST'&&str_ends_with($r->url(),'/documents')){
            $submitted=array_column($r->data(),'id');
            DB::table('restaurants')->where('id',$gone->id)->delete();
            return Http::response(['taskUid'=>13],202);
        }
        if($r->method()==='POST'&&str_ends_with($r->url(),'/documents/delete-batch')){
            $deleted=$r->data();
            return Http::response(['taskUid'=>14],202);
        }
        if(str_contains($r->url(),'/tasks/'))return Http::response(['status'=>'succeeded']);
        throw new RuntimeException('Unexpected simulated request');
    });
    $stats=app(MeilisearchCatalogReconciler::class)->reconcile('restaurants',true);
    expect($submitted)->toContain($gone->id,$retained->id)->and($deleted)->toBe([$gone->id])->and($stats['delete'])->toBe(1);
});

it('does not delete stale records when an upsert task fails', function (): void {
    Restaurant::factory()->create(['name'=>'Current restaurant','is_active'=>true]);
    Http::fake([
        'http://127.0.0.1:17700/indexes/poc_reconcile_test_restaurants/documents'=>Http::response(['taskUid'=>15],202),
        'http://127.0.0.1:17700/indexes/poc_reconcile_test_restaurants/documents?*'=>Http::response(['results'=>[['id'=>2147483643]],'total'=>1]),
        'http://127.0.0.1:17700/tasks/15'=>Http::response(['status'=>'failed']),
    ]);
    expect(fn()=>app(MeilisearchCatalogReconciler::class)->reconcile('restaurants',true))
        ->toThrow(RuntimeException::class,'Meilisearch index task did not succeed');
    Http::assertNotSent(fn(Request $r)=>str_contains($r->url(),'/delete-batch'));
});
