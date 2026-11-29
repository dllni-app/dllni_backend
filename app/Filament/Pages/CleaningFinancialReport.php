<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Support\AdminUiFormatter;
use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Url;
use Modules\Cleaning\Services\CleaningFinancialSummaryService;
use Modules\Cleaning\Services\CleaningOperationsReportingService;
use Modules\Cleaning\Services\CleaningV3CashSettlementService;
use Modules\Cleaning\Services\CleaningV3DisplayFormatter;
use Modules\Cleaning\Services\CleaningV3SupervisorCashAccountingService;

final class CleaningFinancialReport extends Page
{
    /** @var array<int, array{label: string, value: string, description: string, tone: string}> */
    public array $metrics = [];

    #[Url(as: 'section')]
    public string $section = 'overview';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected string $view = 'filament.cleaning-admin.pages.financial-report';

    protected static ?int $navigationSort = 22;

    public static function getNavigationGroup(): ?string
    {
        return \App\Filament\Support\AdminNavigationGroup::cleaning();
    }

    public static function getNavigationLabel(): string
    {
        return __('cleaning_admin.report.nav_label');
    }

    public static function getNavigationTooltip(): ?string
    {
        return app()->isLocale('ar')
            ? 'ملخص القيم المالية الحالية وإيرادات الإدارة.'
            : 'Summary of current financial balances and administration revenue.';
    }

    public function getTitle(): string
    {
        return __('cleaning_admin.report.title');
    }

    public function getSubheading(): ?string
    {
        return app()->isLocale('ar')
            ? 'الإيرادات والأرصدة الحالية وفق دورة الإيداع والمديونية، مع مؤشرات التحصيل اليومي للمخولين. لا تجمع المؤشرات ذات المصادر المختلفة كإيراد واحد.'
            : 'Current revenue and deposit/debt balances, with daily collection indicators for authorized users. Indicators from different sources are not additive revenue.';
    }

    public function mount(): void
    {
        $this->authorizeSection($this->section);
        $this->metrics = $this->computeMetrics();
    }

    public function sections(): array
    {
        return [
            'overview' => __('cleaning_admin.booking_workspace.report_overview'),
            ...(CleaningV3CashSettlementService::authorized()
                ? ['supervisors' => __('cleaning_admin.booking_workspace.supervisor_cash')]
                : []),
        ];
    }

    public function updatedSection(): void
    {
        $this->authorizeSection($this->section);
    }

    public function selectSection(string $section): void
    {
        $this->authorizeSection($section);
        $this->section = $section;
    }

    public function accounts(): array
    {
        abort_unless(CleaningV3CashSettlementService::authorized(), 403);

        return app(CleaningV3SupervisorCashAccountingService::class)->adminSummary();
    }

    private function authorizeSection(string $section): void
    {
        abort_unless(array_key_exists($section, $this->sections()), 403);
    }

    /**
     * @return array<int, array{label: string, value: string, description: string, tone: string}>
     */
    private function computeMetrics(): array
    {
        $summary = app(CleaningFinancialSummaryService::class)->global();

        $metrics = [
            [
                'label' => __('cleaning_admin.booking_workspace.legacy_assignment_value'),
                'value' => $this->money((float) $summary['totalRevenue']),
                'description' => __('cleaning_admin.booking_workspace.legacy_assignment_description'),
                'tone' => 'primary',
            ],
            [
                'label' => app()->isLocale('ar') ? 'إجمالي أرصدة الإيداع الحالية' : 'Current deposit balances',
                'value' => $this->money((float) $summary['currentDepositBalance']),
                'description' => app()->isLocale('ar')
                    ? 'إجمالي المبالغ المودعة والمتبقية حالياً في أرصدة العمال بعد الخصومات والتسويات.'
                    : 'Total amount currently remaining in worker deposit balances after deductions and settlements.',
                'tone' => 'primary',
            ],
            [
                'label' => app()->isLocale('ar') ? 'إجمالي المديونية الحالية' : 'Current debt balance',
                'value' => $this->money((float) $summary['currentDebtBalance']),
                'description' => app()->isLocale('ar')
                    ? 'إجمالي المبالغ المستحقة على العمال بعد نفاد رصيد الإيداع واستخدامهم من حد السماح.'
                    : 'Total amount currently owed by workers after their deposit is exhausted and allowance is used.',
                'tone' => (float) $summary['currentDebtBalance'] > 0 ? 'danger' : 'success',
            ],
            [
                'label' => app()->isLocale('ar') ? 'رصيد عمولة الإدارة الحالي' : 'Current administration commission',
                'value' => $this->money((float) $summary['currentAdminCommissionBalance']),
                'description' => app()->isLocale('ar')
                    ? 'عمولات الإدارة المسجلة التي لم يتم تحصيلها بعد بالسداد أو عند تصفير الحساب المالي.'
                    : 'Recorded administration commission that has not yet been collected by settlement or account closure.',
                'tone' => 'warning',
            ],
            [
                'label' => app()->isLocale('ar') ? 'إجمالي إيرادات الإدارة المحصلة' : 'Collected administration revenue',
                'value' => $this->money((float) $summary['collectedAdminRevenue']),
                'description' => app()->isLocale('ar')
                    ? 'إجمالي عمولات الإدارة التي تم تحصيلها فعلياً، سواء بسداد مديونية حد السماح أو عند تصفير الحساب المالي.'
                    : 'Total administration commission actually collected through allowance-debt settlements or financial account closure.',
                'tone' => 'success',
            ],
        ];

        // Preserve the legacy balance definitions. Daily V3 receipts and computed
        // margin are distinct metrics from the existing reporting owner.
        if (CleaningBookingResource::canViewAny() && CleaningV3CashSettlementService::authorized()) {
            $reporting = app(CleaningOperationsReportingService::class);
            $cash = $reporting->verifiedCashForDay();
            $metrics = [...$metrics,
                [
                    'label' => __('cleaning_admin.booking_workspace.daily_margin'),
                    'scope' => 'daily',
                    'value' => CleaningV3DisplayFormatter::money($reporting->adminRevenueForDay()),
                    'description' => __('cleaning_admin.booking_workspace.daily_margin_description'),
                    'tone' => 'primary',
                ],
                [
                    'label' => __('cleaning_admin.booking_workspace.daily_treasury'),
                    'scope' => 'daily',
                    'value' => CleaningV3DisplayFormatter::money($cash['treasuryCustomerCashSyp']),
                    'description' => __('cleaning_admin.booking_workspace.daily_treasury_description'),
                    'tone' => 'success',
                ],
                [
                    'label' => __('cleaning_admin.booking_workspace.daily_supervisor_receipts'),
                    'scope' => 'daily',
                    'value' => CleaningV3DisplayFormatter::money($cash['supervisorCompanyReceiptsSyp']),
                    'description' => __('cleaning_admin.booking_workspace.daily_supervisor_description'),
                    'tone' => 'success',
                ],
            ];
        }

        return $metrics;
    }

    private function money(float $value): string
    {
        return AdminUiFormatter::formatCurrency($value, 0, 'SYP');
    }
}
