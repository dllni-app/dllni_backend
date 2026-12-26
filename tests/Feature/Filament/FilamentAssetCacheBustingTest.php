<?php

declare(strict_types=1);

use App\Filament\Support\Assets\FilamentAssetVersion;
use Filament\Support\Assets\Css;
use Filament\Support\Assets\Js;
use Filament\Support\Facades\FilamentAsset;

it('appends published file content hashes to Filament script, alpine, and stylesheet URLs', function (): void {
    FilamentAssetVersion::flush();

    $supportHash = substr((string) md5_file(public_path('js/filament/support/support.js')), 0, 8);
    $appHash = substr((string) md5_file(public_path('js/filament/filament/app.js')), 0, 8);
    $tabsHash = substr((string) md5_file(public_path('js/filament/schemas/components/tabs.js')), 0, 8);

    $supportSrc = FilamentAsset::getScriptSrc('support', 'filament/support');
    $appSrc = FilamentAsset::getScriptSrc('app', 'filament/filament');
    $tabsSrc = FilamentAsset::getAlpineComponentSrc('tabs', 'filament/schemas');
    $renderedScripts = FilamentAsset::renderScripts(withCore: true);

    expect($supportSrc)->toContain("js/filament/support/support.js?v=")
        ->and($supportSrc)->toEndWith("-{$supportHash}")
        ->and($appSrc)->toContain("js/filament/filament/app.js?v=")
        ->and($appSrc)->toEndWith("-{$appHash}")
        ->and($tabsSrc)->toContain("js/filament/schemas/components/tabs.js?v=")
        ->and($tabsSrc)->toEndWith("-{$tabsHash}")
        ->and($renderedScripts)->toContain($supportSrc)
        ->and($renderedScripts)->toContain($appSrc);

    $remoteScript = Js::make('remote-test', 'https://cdn.example.com/example.js');
    expect($remoteScript->getSrc())->toBe('https://cdn.example.com/example.js');

    $missingStyle = Css::make('missing-test')->package('app');
    expect($missingStyle->getHref())->not->toContain('--');

    $this->get('/admin/login')
        ->assertOk()
        ->assertSee("js/filament/support/support.js?v=", false)
        ->assertSee("-{$supportHash}", false)
        ->assertSee("js/filament/filament/app.js?v=", false)
        ->assertSee("-{$appHash}", false);
});
