<?php

namespace App\Filament\Pages;

use App\Models\User;
use App\Models\RkaPlatform\{
    Organization, Membership, Unit, Cycle, BudgetLine, SharedPool, Question,
    QuestionInstance, Invitation, Answer, Synthesis, BookTemplate, Book,
    JournalBatch, NarrativeConflict, ApprovalPolicy, ApprovalRequest, BudgetRevision, SharedPoolRevision
};
use App\Services\RkaPlatform\{
    TenantAccess, AuditTrail, ContributionService, QuestionRules,
    SharedCostAllocator, JournalSpreadsheetImporter, BookPublishingService, FinancialApprovalService,
    EvidenceService, FinancialReconciliationService, FinancialClosingService,
    MaterialityExceptionService, OrganizationRoleCatalog, SharingImpactGovernance, BudgetRevisionService, SharedPoolRevisionService
};
use Filament\Pages\Page;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\WithFileUploads;
use App\Models\RkaPlatform\EvidenceRecord;

class RkaPlatformWorkspace extends Page
{
    use WithFileUploads;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-text';
    protected static ?string $navigationLabel = 'Workspace RKA';
    protected static string|\UnitEnum|null $navigationGroup = 'Rencana Kerja & Anggaran';
    protected static ?int $navigationSort = 2;
    protected string $view = 'filament.pages.rka-platform-workspace';

    public ?int $organizationId = null;
    public ?int $cycleId = null;
    public ?int $instanceId = null;
    public ?int $bookId = null;
    public ?int $sectionId = null;
    #[Locked]
    public ?int $reviewBudgetId = null;
    #[Locked]
    public ?int $reviewImportUnitId = null;
    #[Locked]
    public string $reviewImportFingerprint = '';
    public string $budgetSimulationUnit = '';
    public bool $budgetSimulationActivityOnly = false;
    public string $budgetSimulationDestination = '';
    public string $budgetSimulationSearch = '';
    public array $budgetSimulationLines = [
        ['id' => '', 'amount' => ''],
        ['id' => '', 'amount' => ''],
    ];
    #[Locked]
    public array $budgetSimulationResult = [];
    public string $budgetRevisionReason = '';
    #[Locked]
    public int $budgetRevisionHistoryLimit = 20;
    #[Locked]
    public bool $monevOpen = false;

    public string $orgName = '';
    public string $orgBrand = '';
    public string $orgCurrency = 'IDR';
    public string $orgLocale = 'id';
    public string $orgTimezone = 'Asia/Jakarta';
    public string $orgColor = '#1e3a5f';
    public string $unitCode = '';
    public string $unitName = '';
    public string $memberEmail = '';
    public string $memberRole = 'contributor';
    public string $newWorkflowRoleCode = '';
    public string $newWorkflowRoleLabel = '';
    public string $cycleName = '';
    public string $cycleYear = '';
    public string $cycleStart = '';
    public string $cycleEnd = '';
    public string $questionCode = '';
    public string $questionText = '';
    public string $questionDomain = 'general';
    public string $questionOwnerRole = 'reviewer';
    public string $questionRulesJson = '{}';
    public string $questionEvidenceJson = '{}';
    public bool $questionEvidenceRequired = false;
    public bool $questionAdvanced = false;
    public ?int $newQuestionId = null;
    public ?int $newOwnerUserId = null;
    public ?int $newReviewerUserId = null;
    public ?int $newUnitId = null;
    public string $questionContextJson = '{}';
    public ?int $inviteUserId = null;
    public int $inviteDays = 7;
    public string $answerText = '';
    public int $answerRevision = 0;
    public string $synthesisText = '';
    public array $synthesisAnswerIds = [];
    public string $lineName = '';
    public string $lineAccountCode = '';
    public string $lineGroup = '';
    public string $lineSubgroup = '';
    public string $lineMeasure = '';
    public string $lineCalculationMode = 'manual';
    public string $lineQuantity = '';
    public string $lineUnitPrice = '';
    public string $lineCategory = 'operational';
    public string $lineAmount = '';
    public array $linePeriods = [];
    public string $lineActivityMode = 'none';
    public array $lineActivityMonths = [];
    public ?int $lineUnitId = null;
    #[Locked]
    public ?int $editBudgetDraftId = null;
    #[Locked]
    public string $editBudgetDraftHash = '';
    public string $budgetDraftSearch = '';
    public $budgetFile = null;
    public ?int $budgetImportUnitId = null;
    #[Locked]
    public array $budgetImportPreview = [];
    public string $poolName = '';
    public string $poolCode = '';
    public string $poolAmount = '';
    public string $poolMethod = 'equal';
    public array $poolDrivers = [];
    #[Locked]
    public ?int $poolRevisionId = null;
    #[Locked]
    public string $poolRevisionHash = '';
    public string $poolRevisionReason = '';
    public ?int $impactPoolId = null;
    public string $impactChangeType = 'baseline';
    public string $impactTier = 'approve';
    public string $impactReason = '';
    public ?string $impactDueAt = null;
    public ?int $reviewEscalationPoolId = null;
    public ?int $reviewEscalationUnitId = null;
    public string $reviewEscalationReason = '';
    public string $templateName = '';
    public string $templateSections = '';
    public ?int $newTemplateId = null;
    public string $bookTitle = '';
    public string $bookKind = 'planning';
    public string $sectionContent = '';
    public string $journalSource = 'primary';
    public string $journalMappingJson = '{}';
    public $journalFile = null;
    public $answerEvidenceFile = null;
    public string $legacySource = 'investment';
    public ?int $legacyUnitId = null;
    public array $legacyPreview = [];
    public array $legacyMapping = ['sourceUnit' => '', 'sourceCategory' => '', 'targetUnit' => '', 'targetCategory' => ''];
    #[Locked]
    public array $legacyMappingPreview = [];
    public bool $legacyMappingConfirmed = false;

    public string $budgetProfileJson = '{"income_categories":[],"expense_categories":[]}';
    public string $budgetIncomeCategories = '';
    public string $budgetExpenseCategories = '';
    public string $budgetInvestmentMode = 'unclassified';
    public string $budgetInvestmentCategories = '';
    public string $budgetExcludedIncomeCategories = '';
    public bool $budgetSharingAlreadyInExpense = false;
    public bool $budgetAdvanced = false;
    public bool $cashProjectionConfirmed = false;
    public string $cashOpeningBalance = '';
    public string $cashOpeningReference = '';
    public string $cashNoncashCategories = '';
    public array $cashAdditionalFlows = [];
    public bool $cashSharingInternal = false;
    public string $cashSharingReference = '';


    public ?int $memberUnitId = null;
    public string $mappingSource = 'primary';
    public string $mappingAccount = '';
    public string $mappingClass = 'expense';
    public string $mappingCategory = '';
    public ?int $mappingUnitId = null;
    public string $policyAction = 'cycle.close';
    public string $policyRisk = 'normal';
    public string $cycleCloseRisk = 'normal';
    public string $policyStepsJson = '[]';
    public string $cycleApprovalReason = '';
    public string $approvalDecisionReason = '';
    public ?int $disputePoolId = null;
    public ?int $disputeUnitId = null;
    public string $disputeReason = '';
    public string $disputeResolution = '';
    public string $materialityAmount = '';
    public string $materialityBasisPoints = '';
    public ?int $exceptionBudgetId = null;
    public string $exceptionReason = '';

    public function mount(): void
    {
        $this->organizationId = Membership::query()->where('user_id', auth()->id())
            ->where('active', true)->orderBy('organization_id')->value('organization_id');
        if ($this->organizationId) {
            $this->cycleId = Cycle::query()->where('organization_id', $this->organizationId)
                ->orderByDesc('year')->value('id');
            $this->loadBranding();
            $this->loadBudgetProfile();
        }
    }

    private function access(): TenantAccess { return app(TenantAccess::class); }
    private function audit(): AuditTrail { return app(AuditTrail::class); }

    private function resetWorkspaceDrafts(): void
    {
        $keep = ['organizationId', 'cycleId', 'orgBrand', 'orgCurrency', 'orgLocale', 'orgTimezone', 'orgColor'];
        $fields = [];
        foreach ((new \ReflectionClass(self::class))->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->getDeclaringClass()->getName() === self::class && !$property->isStatic() && !in_array($property->getName(), $keep, true)) {
                $fields[] = $property->getName();
            }
        }
        $this->reset($fields);
        $this->resetValidation();
    }

    private function orgId(): int
    {
        if (!$this->organizationId) abort(403, 'Belum mempunyai organisasi.');
        $this->access()->membership($this->organizationId, (int)auth()->id());
        return $this->organizationId;
    }

    private function managers(): void
    {
        $this->access()->requireRole($this->orgId(), (int)auth()->id(), ['owner', 'admin']);
    }

    private function cycle(): Cycle
    {
        return Cycle::query()->where('organization_id', $this->orgId())
            ->findOrFail($this->cycleId);
    }

    private function instance(): QuestionInstance
    {
        $instance = QuestionInstance::query()->where('organization_id', $this->orgId())
            ->where('cycle_id', $this->cycleId)->findOrFail($this->instanceId);
        $this->access()->requireReadInstance($instance, (int)auth()->id());
        return $instance;
    }

    private function book(): Book
    {
        $book = Book::query()->where('organization_id', $this->orgId())
            ->where('cycle_id', $this->cycleId)->findOrFail($this->bookId);
        $this->access()->requireRole($book->organization_id, (int)auth()->id(),
            ['owner', 'admin', 'editor', 'reviewer', 'publisher']);
        return $book;
    }

    public function createOrganization(): void
    {
        abort_unless(auth()->user()->hasAnyRole(['superadmin', 'admin-keuangan']), 403);
        $this->validate(['orgName' => 'required|string|min:3|max:150']);
        DB::transaction(function () {
            $org = Organization::create([
                'name' => trim($this->orgName),
                'brand_name' => trim($this->orgName),
                'slug' => Str::slug($this->orgName).'-'.Str::lower(Str::random(7)),
                'currency' => config('rka_platform.currency', 'IDR'),
                'locale' => config('rka_platform.locale', 'id'),
                'timezone' => config('rka_platform.timezone', 'Asia/Jakarta'),
            ]);
            Membership::create([
                'organization_id' => $org->id, 'user_id' => auth()->id(), 'roles' => ['owner'],
            ]);
            $this->audit()->record($org->id, (int)auth()->id(), 'organization.created', 'organization', $org->id);
            $this->organizationId = $org->id;
        });
        $this->cycleId = null;
        $this->resetWorkspaceDrafts();
        $this->loadBranding();
        \Filament\Notifications\Notification::make()->success()->title('Organisasi dibuat.')->send();
    }

    public function selectOrganization(int $id): void
    {
        $this->access()->membership($id, (int)auth()->id());
        $this->resetWorkspaceDrafts();
        $this->organizationId = $id;
        $this->cycleId = Cycle::query()->where('organization_id', $id)->orderByDesc('year')->value('id');
        $this->instanceId = $this->bookId = $this->sectionId = null;
        $this->loadBranding();
        $this->loadBudgetProfile();
    }

    private function loadBranding(): void
    {
        if (!$this->organizationId) return;
        $org = Organization::findOrFail($this->orgId());
        $this->orgBrand = $org->brand_name ?: $org->name;
        $this->orgCurrency = $org->currency;
        $this->orgLocale = $org->locale;
        $this->orgTimezone = $org->timezone;
        $this->orgColor = $org->primary_color;
    }

    public function updateBranding(): void
    {
        $this->managers();
        $this->validate([
            'orgBrand' => 'required|string|max:150',
            'orgCurrency' => 'required|regex:/^[A-Z]{3}$/',
            'orgLocale' => 'required|regex:/^[a-z]{2}(?:_[A-Z]{2})?$/',
            'orgTimezone' => 'required|timezone',
            'orgColor' => 'required|regex:/^#[0-9a-fA-F]{6}$/',
        ]);
        $org = Organization::findOrFail($this->orgId());
        if ($org->currency !== $this->orgCurrency) {
            $approvedBudgetExists = BudgetLine::query()->where('organization_id', $org->id)
                ->where('status', 'approved')->exists();
            $approvedPoolExists = SharedPool::query()->where('organization_id', $org->id)
                ->where('status', 'approved')->exists();
            $publishedBookExists = Book::query()->where('organization_id', $org->id)
                ->where('status', 'published')->exists();
            if ($approvedBudgetExists || $approvedPoolExists || $publishedBookExists) {
                throw ValidationException::withMessages([
                    'orgCurrency' => 'Mata uang tidak boleh diganti setelah ada anggaran/alokasi yang disahkan atau buku diterbitkan.',
                ]);
            }
        }
        $org->update([
            'brand_name' => $this->orgBrand, 'currency' => $this->orgCurrency,
            'locale' => $this->orgLocale, 'timezone' => $this->orgTimezone,
            'primary_color' => $this->orgColor,
        ]);
        $this->audit()->record($org->id, (int)auth()->id(), 'organization.branding_updated', 'organization', $org->id);
        \Filament\Notifications\Notification::make()->success()->title('Pengaturan organisasi diperbarui.')->send();
    }

    public function addMember(): void
    {
        $this->managers();
        $this->validate([
            'memberEmail' => 'required|email|max:255',
            'memberRole' => 'required|string|max:50',
            'memberUnitId' => 'nullable|integer',
        ]);
        app(OrganizationRoleCatalog::class)->validateAssignable($this->orgId(), $this->memberRole);
        $user = User::query()->where('email', $this->memberEmail)->first();
        if (!$user) throw ValidationException::withMessages(['memberEmail' => 'Pengguna harus memiliki akun existing.']);
        $existing = Membership::query()->where('organization_id', $this->orgId())
            ->where('user_id', $user->id)->first();
        if ($existing && in_array('owner', $existing->roles ?? [], true)) {
            throw ValidationException::withMessages(['memberEmail' => 'Kewenangan owner tidak boleh ditimpa.']);
        }
        if ($this->memberUnitId !== null) {
            Unit::where('organization_id', $this->orgId())->findOrFail($this->memberUnitId);
        }
        if ($this->memberRole === 'unit_manager' && $this->memberUnitId === null) {
            throw ValidationException::withMessages(['memberUnitId' => 'Penanggung jawab unit wajib memiliki unit.']);
        }
        $membership = Membership::updateOrCreate(
            ['organization_id' => $this->orgId(), 'user_id' => $user->id],
            ['roles' => [$this->memberRole], 'unit_id' => $this->memberUnitId, 'active' => true]
        );
        $this->audit()->record($this->orgId(), (int)auth()->id(), 'membership.assigned', 'membership', $membership->id, ['role' => $this->memberRole]);
        $this->memberEmail = '';
        $this->memberUnitId = null;
        \Filament\Notifications\Notification::make()->success()->title('Anggota ditambahkan.')->send();
    }

    public function addWorkflowRole(): void
    {
        $this->validate(['newWorkflowRoleCode' => 'required|regex:/^[a-z][a-z0-9_-]{1,49}$/',
            'newWorkflowRoleLabel' => 'required|string|min:3|max:100']);
        app(OrganizationRoleCatalog::class)->add($this->orgId(), (int)auth()->id(),
            $this->newWorkflowRoleCode, $this->newWorkflowRoleLabel);
        $this->newWorkflowRoleCode = $this->newWorkflowRoleLabel = '';
        \Filament\Notifications\Notification::make()->success()->title('Role kerja organisasi tersedia untuk penugasan dan matriks approval.')->send();
    }

    public function createUnit(): void
    {
        $this->managers();
        $this->validate(['unitCode' => 'required|max:50|regex:/^[a-zA-Z0-9_.-]+$/',
            'unitName' => 'required|max:160']);
        $unit = Unit::create([
            'organization_id' => $this->orgId(), 'code' => $this->unitCode, 'name' => $this->unitName,
        ]);
        $this->audit()->record($this->orgId(), (int)auth()->id(), 'unit.created', 'unit', $unit->id);
        $this->unitCode = $this->unitName = '';
        \Filament\Notifications\Notification::make()->success()->title('Unit dibuat.')->send();
    }

    private function loadBudgetProfile(): void
    {
        if (!$this->organizationId || !$this->cycleId) return;
        $cycle = Cycle::where('organization_id', $this->orgId())->find($this->cycleId);
        $profile = \App\Services\RkaPlatform\BudgetSummaryService::profileFor($cycle) ??
            ['income_categories' => [], 'expense_categories' => []];
        $this->budgetProfileJson = json_encode($profile, JSON_UNESCAPED_UNICODE);
        $this->budgetIncomeCategories = implode(', ', $profile['income_categories'] ?? []);
        $this->budgetExpenseCategories = implode(', ', $profile['expense_categories'] ?? []);
        $this->budgetExcludedIncomeCategories = implode(', ', $profile['excluded_income_categories'] ?? []);
        $this->budgetInvestmentMode = array_key_exists('investment_categories',$profile)
            ? (empty($profile['investment_categories']) ? 'none' : 'split') : 'unclassified';
        $this->budgetInvestmentCategories = implode(', ', $profile['investment_categories'] ?? []);
        $this->budgetSharingAlreadyInExpense = (bool)($profile['sharing_already_in_expense'] ?? false);
        $this->cycleCloseRisk = ($cycle?->settings ?? [])['close_risk'] ?? 'normal';
        $this->loadCashProjection($cycle);
    }

    private function loadCashProjection(?Cycle $cycle): void
    {
        $this->reset('cashProjectionConfirmed','cashOpeningBalance','cashOpeningReference','cashNoncashCategories','cashAdditionalFlows','cashSharingInternal','cashSharingReference');
        if (!$cycle || !$this->access()->hasRole($cycle->organization_id,(int)auth()->id(),['owner','admin','finance'])) return;
        $cash = ($cycle->settings ?? [])[\App\Services\RkaPlatform\PlanningCashProjection::KEY] ?? null;
        if (!is_array($cash)) return;
        $this->cashProjectionConfirmed = ($cash['confirmed'] ?? null) === true;
        $this->cashOpeningBalance = is_string($cash['opening_balance'] ?? null) ? $cash['opening_balance'] : '';
        $this->cashOpeningReference = is_string($cash['reference'] ?? null) ? $cash['reference'] : '';
        $codes = $cash['noncash_categories'] ?? [];
        $this->cashNoncashCategories = is_array($codes) ? implode(', ',array_filter($codes,'is_string')) : '';
        $this->cashSharingInternal = ($cash['sharing_internal'] ?? false) === true;
        $this->cashSharingReference = is_string($cash['sharing_reference'] ?? null) ? $cash['sharing_reference'] : '';
        $rows = $cash['additional_flows'] ?? [];
        if (is_array($rows)) {
            foreach (array_slice($rows,0,\App\Services\RkaPlatform\PlanningCashProjection::MAX_FLOWS) as $row) {
                if (!is_array($row)) continue;
                $this->cashAdditionalFlows[] = array_map(fn ($key) => is_string($row[$key] ?? null) ? $row[$key] : '',
                    ['type'=>'type','month'=>'month','amount'=>'amount','reference'=>'reference']);
            }
        }
    }

    public function addCashFlow(): void
    {
        $this->access()->requireRole($this->orgId(),(int)auth()->id(),['owner','admin','finance']);
        abort_unless($this->cycle()->status === 'draft',403);
        if (count($this->cashAdditionalFlows) >= \App\Services\RkaPlatform\PlanningCashProjection::MAX_FLOWS) return;
        $this->cashAdditionalFlows[] = ['type'=>'','month'=>'','amount'=>'','reference'=>''];
    }

    public function removeCashFlow(int $index): void
    {
        $this->access()->requireRole($this->orgId(),(int)auth()->id(),['owner','admin','finance']);
        abort_unless($this->cycle()->status === 'draft',403);
        unset($this->cashAdditionalFlows[$index]);
        $this->cashAdditionalFlows = array_values($this->cashAdditionalFlows);
    }

    public function saveCashProjection(): void
    {
        $this->access()->requireRole($this->orgId(),(int)auth()->id(),['owner','admin','finance']);
        $this->validate([
            'cashOpeningBalance'=>'string|max:24','cashOpeningReference'=>'string|max:180','cashNoncashCategories'=>'string|max:16300',
            'cashAdditionalFlows'=>'array|max:60','cashSharingReference'=>'string|max:180',
        ]);
        app(\App\Services\RkaPlatform\PlanningCashProjection::class)->save($this->cycle(),(int)auth()->id(),
            $this->cashProjectionConfirmed,$this->cashOpeningBalance,$this->cashOpeningReference,$this->cashNoncashCategories,
            $this->cashAdditionalFlows,$this->cashSharingInternal,$this->cashSharingReference);
        $this->loadCashProjection($this->cycle());
        \Filament\Notifications\Notification::make()->success()->title('Asumsi proyeksi kas disimpan.')->send();
    }

    public function saveBudgetProfile(): void
    {
        $this->access()->requireRole($this->orgId(), (int)auth()->id(), ['owner','admin','finance']);
        $cycle = $this->cycle();
        if ($this->budgetAdvanced) {
            try {
                $profile = json_decode($this->budgetProfileJson, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw ValidationException::withMessages(['budgetProfileJson' => 'Format profil harus JSON yang valid.']);
            }
            if (!is_array($profile)) {
                throw ValidationException::withMessages(['budgetProfileJson' => 'Profil anggaran harus berupa objek JSON.']);
            }
        } else {
            $codes = static fn (string $text): array => array_values(array_filter(
                array_map('trim', preg_split('/[,;\r\n]+/', $text)),
                static fn ($value) => $value !== ''
            ));
            $this->validate(['budgetInvestmentMode'=>'required|in:unclassified,none,split']);
            $profile = [
                'income_categories' => $codes($this->budgetIncomeCategories),
                'expense_categories' => $codes($this->budgetExpenseCategories),
                'excluded_income_categories' => $codes($this->budgetExcludedIncomeCategories),
                'sharing_already_in_expense' => $this->budgetSharingAlreadyInExpense,
            ];
            if ($this->budgetInvestmentMode === 'none') $profile['investment_categories'] = [];
            if ($this->budgetInvestmentMode === 'split') {
                $profile['investment_categories'] = $codes($this->budgetInvestmentCategories);
                if (!$profile['investment_categories']) {
                    throw ValidationException::withMessages(['budgetProfileJson'=>'Isi kode kategori investasi atau pilih tidak ada investasi.']);
                }
            }
        }
        app(\App\Services\RkaPlatform\BudgetSummaryService::class)->validateProfile($profile);
        DB::transaction(function () use ($cycle, $profile) {
            $cycle = Cycle::where('organization_id', $cycle->organization_id)->whereKey($cycle->id)->lockForUpdate()->firstOrFail();
            if ($cycle->status !== 'draft' || BudgetLine::where('organization_id', $cycle->organization_id)
                ->where('cycle_id', $cycle->id)->where('status', 'approved')->exists()) {
                throw ValidationException::withMessages(['budgetProfileJson' => 'Profil dikunci setelah anggaran disetujui.']);
            }
            // Existing cutover assignments cannot be reclassified into the wrong spending type.
            if (\App\Services\RkaPlatform\BudgetSummaryService::separatesInvestment(\App\Services\RkaPlatform\BudgetSummaryService::profileFor($cycle)) &&
                !\App\Services\RkaPlatform\BudgetSummaryService::separatesInvestment($profile) &&
                DB::table('rka_legacy_cutovers')->where('organization_id',$cycle->organization_id)->where('cycle_id',$cycle->id)->exists()) {
                throw ValidationException::withMessages(['budgetProfileJson'=>'Klasifikasi investasi tidak dapat dihapus setelah pengalihan anggaran legacy.']);
            }
            if (\App\Services\RkaPlatform\BudgetSummaryService::separatesInvestment($profile)) {
                $cutovers = DB::table('rka_legacy_cutovers as cutover')
                    ->join('rka_categories as category','category.id','=','cutover.source_category_id')
                    ->where('cutover.organization_id',$cycle->organization_id)->where('cutover.cycle_id',$cycle->id)
                    ->where('category.direction','expense')
                    ->whereIn('category.code',array_keys(\App\Services\RkaConsolidation::CATEGORIES))
                    ->get(['category.code','cutover.target_category']);
                foreach ($cutovers as $cutover) {
                    if (($cutover->code === 'investment') !== \App\Services\RkaPlatform\BudgetSummaryService::isInvestment($profile,$cutover->target_category)) {
                        throw ValidationException::withMessages(['budgetProfileJson'=>'Klasifikasi tidak sesuai dengan pengalihan investasi/biaya legacy yang sudah dikonfirmasi. Periksa kategori tujuan.']);
                    }
                }
            }
            $settings = $cycle->settings ?? [];
            // Keep the historical storage key on existing cycles to avoid needless hash changes.
            $profileKey = array_key_exists('kpi_profile', $settings) && !array_key_exists('budget_profile', $settings)
                ? 'kpi_profile' : 'budget_profile';
            $cycle->update(['settings' => array_merge($settings, [$profileKey => $profile])]);
        });
        $this->budgetProfileJson = json_encode($profile, JSON_UNESCAPED_UNICODE);
        $this->budgetIncomeCategories = implode(', ', $profile['income_categories']);
        $this->budgetExpenseCategories = implode(', ', $profile['expense_categories']);
        $this->budgetExcludedIncomeCategories = implode(', ', $profile['excluded_income_categories'] ?? []);
        $this->budgetInvestmentMode = array_key_exists('investment_categories',$profile)
            ? (empty($profile['investment_categories']) ? 'none' : 'split') : 'unclassified';
        $this->budgetInvestmentCategories = implode(', ', $profile['investment_categories'] ?? []);
        $this->budgetSharingAlreadyInExpense = (bool)($profile['sharing_already_in_expense'] ?? false);
        $this->audit()->record($cycle->organization_id, (int)auth()->id(), 'budget_profile.updated', 'cycle', $cycle->id);
        $this->prepareFinancialDraft();
        \Filament\Notifications\Notification::make()->success()->title('Profil anggaran disimpan untuk siklus ini.')->send();
    }

    public function createCycle(): void
    {
        $this->managers();
        $this->validate([
            'cycleName' => 'required|max:160', 'cycleYear' => 'required|integer|between:2000,2100',
            'cycleStart' => 'required|date', 'cycleEnd' => 'required|date|after:cycleStart',
        ]);
        // Carry forward only validated, editable budget category definitions.
        // Journal mappings, approvals, and financial decisions must never be inherited as approved.
        $settings = ['sharing_unit_approval_policy' => 'impact_based'];
        $previous = Cycle::where('organization_id', $this->orgId())
            ->where('year', '<', (int)$this->cycleYear)->orderByDesc('year')->first();
        $oldProfile = \App\Services\RkaPlatform\BudgetSummaryService::profileFor($previous) ?? null;
        if (is_array($oldProfile)) {
            try {
                app(\App\Services\RkaPlatform\BudgetSummaryService::class)->validateProfile($oldProfile);
                $settings['budget_profile'] = $oldProfile;
            } catch (ValidationException $exception) {
                // A historical invalid profile cannot prevent a new cycle from being created.
            }
        }
        $cycle = Cycle::create([
            'organization_id' => $this->orgId(), 'name' => $this->cycleName, 'year' => $this->cycleYear,
            'starts_on' => $this->cycleStart, 'ends_on' => $this->cycleEnd,
            'settings' => $settings,
        ]);
        $this->cycleId = $cycle->id;
        $this->resetWorkspaceDrafts();
        $this->loadBudgetProfile();
        $this->audit()->record($this->orgId(), (int)auth()->id(), 'cycle.created', 'cycle', $cycle->id);
        \Filament\Notifications\Notification::make()->success()->title('Siklus RKA dibuat.')->send();
    }

    public function selectCycle(int $id): void
    {
        Cycle::query()->where('organization_id', $this->orgId())->findOrFail($id);
        $this->resetWorkspaceDrafts();
        $this->cycleId = $id;
        $this->instanceId = $this->bookId = $this->sectionId = null;
        $this->loadBudgetProfile();
    }

    public function previewLegacy(): void
    {
        abort_unless(auth()->user()->hasRole('superadmin'), 403);
        $this->validate(['legacySource' => 'required|string', 'legacyUnitId' => 'required|integer']);
        $this->legacyPreview = app(\App\Services\RkaPlatform\LegacyBudgetPreviewService::class)
            ->preview((int)auth()->id(), $this->legacySource, $this->legacyUnitId);
    }

    public function updatedLegacyMapping(): void
    {
        $this->reset('legacyMappingPreview', 'legacyMappingConfirmed');
        $this->resetValidation();
    }

    private function legacyMappingInput(): array
    {
        abort_unless(auth()->user()->hasRole('superadmin'), 403);
        $this->access()->requireRole($this->orgId(), (int) auth()->id(), ['owner','admin','finance']);
        $v = $this->validate([
            'legacyMapping.sourceUnit' => 'required|integer|min:1',
            'legacyMapping.sourceCategory' => 'required|integer|min:1',
            'legacyMapping.targetUnit' => 'required|integer|min:1',
            'legacyMapping.targetCategory' => 'required|string|max:80',
        ])['legacyMapping'];
        return [(int)$v['sourceUnit'],(int)$v['sourceCategory'],(int)$v['targetUnit'],$v['targetCategory']];
    }

    public function previewLegacyMapping(): void
    {
        $this->reset('legacyMappingPreview','legacyMappingConfirmed');
        $this->resetValidation();
        $input = $this->legacyMappingInput();
        $this->legacyMappingPreview = app(\App\Services\RkaPlatform\LegacyBudgetTransfer::class)
            ->preview($this->cycle(), (int)auth()->id(), ...$input);
    }

    public function transferLegacyBudget(): void
    {
        $this->resetValidation();
        $input = $this->legacyMappingInput();
        $count = app(\App\Services\RkaPlatform\LegacyBudgetTransfer::class)->transfer(
            $this->cycle(), (int)auth()->id(), ...[...$input, $this->legacyMappingPreview['fingerprint'] ?? '', $this->legacyMappingConfirmed]
        );
        $this->reset('legacyMapping','legacyMappingPreview','legacyMappingConfirmed');
        $this->prepareFinancialDraft();
        \Filament\Notifications\Notification::make()->success()->title($count.' rincian RKA lama dibuat sebagai draf.')->send();
    }

    public function createQuestion(): void
    {
        $this->managers();
        $this->validate([
            'questionCode' => 'required|max:70|regex:/^[a-zA-Z0-9_.-]+$/',
            'questionText' => 'required|string|max:15000',
            'questionDomain' => 'required|string|max:80',
            'questionOwnerRole' => 'required|string|max:80',
        ]);
        if ($this->questionAdvanced) {
            try {
                $rules = json_decode($this->questionRulesJson, true, 512, JSON_THROW_ON_ERROR);
                $evidence = json_decode($this->questionEvidenceJson, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw ValidationException::withMessages(['questionRulesJson' => 'Format JSON pertanyaan tidak valid.']);
            }
            if (!is_array($rules) || !is_array($evidence)) {
                throw ValidationException::withMessages(['questionRulesJson' => 'Aturan harus berupa objek JSON.']);
            }
        } else {
            $rules = [];
            $evidence = ['required' => $this->questionEvidenceRequired];
        }
        app(QuestionRules::class)->applies($rules, []);
        $question = Question::create([
            'organization_id' => $this->orgId(), 'code' => $this->questionCode,
            'prompt' => $this->questionText, 'domain' => $this->questionDomain,
            'owner_role' => $this->questionOwnerRole, 'rules' => $rules, 'evidence_policy' => $evidence,
        ]);
        $this->audit()->record($this->orgId(), (int)auth()->id(), 'question.created', 'question', $question->id);
        $this->newQuestionId = $question->id;
        $this->questionCode = $this->questionText = '';
        \Filament\Notifications\Notification::make()->success()->title('Pertanyaan ditambahkan.')->send();
    }

    public function assignQuestionsAutomatically(): void
    {
        $this->managers();
        $result = app(\App\Services\RkaPlatform\QuestionAssignmentAutomation::class)
            ->assign($this->cycle(), (int)auth()->id());
        \Filament\Notifications\Notification::make()->success()->title($result['created'].' penugasan dibuat otomatis; '.
            $result['skipped'].' dilewati (sudah ada, tidak cocok, atau penanggung jawab ambigu).')->send();
    }

    public function createInstance(): void
    {
        $this->managers(); $cycle = $this->cycle();
        $this->validate([
            'newQuestionId' => 'required|integer', 'newOwnerUserId' => 'required|integer',
            'newReviewerUserId' => 'required|integer|different:newOwnerUserId',
            'newUnitId' => 'nullable|integer',
        ]);
        $question = Question::query()->where('organization_id', $this->orgId())
            ->where('active', true)->findOrFail($this->newQuestionId);
        $this->access()->membership($this->orgId(), $this->newOwnerUserId);
        $this->access()->requireRole($this->orgId(), $this->newReviewerUserId, ['owner','admin','reviewer']);
        if ($this->newUnitId !== null) {
            Unit::query()->where('organization_id', $this->orgId())->findOrFail($this->newUnitId);
        }
        try {
            $context = json_decode($this->questionContextJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw ValidationException::withMessages(['questionContextJson' => 'Format konteks JSON tidak valid.']);
        }
        if (!is_array($context) || !app(QuestionRules::class)->applies($question->rules ?? [], $context)) {
            throw ValidationException::withMessages(['questionContextJson' => 'Kondisi pertanyaan tidak cocok.']);
        }
        $instance = QuestionInstance::create([
            'organization_id' => $this->orgId(), 'cycle_id' => $cycle->id,
            'question_id' => $question->id, 'owner_user_id' => $this->newOwnerUserId,
            'reviewer_user_id' => $this->newReviewerUserId, 'unit_id' => $this->newUnitId,
            'prompt_snapshot' => $question->prompt, 'rules_snapshot' => $question->rules,
        ]);
        $this->instanceId = $instance->id;
        $this->audit()->record($this->orgId(), (int)auth()->id(), 'question.assigned', 'question_instance', $instance->id);
        \Filament\Notifications\Notification::make()->success()->title('Pertanyaan ditugaskan.')->send();
    }

    public function selectInstance(int $id): void
    {
        $instance = QuestionInstance::query()->where('organization_id', $this->orgId())
            ->where('cycle_id', $this->cycle()->id)->findOrFail($id);
        $this->access()->requireReadInstance($instance, (int)auth()->id());
        $this->instanceId = $id;
        $this->reset('answerEvidenceFile','inviteUserId');
        $this->resetValidation();
        $this->answerRevision = (int)(Answer::query()->where('instance_id', $id)
            ->where('author_id', auth()->id())->max('revision') ?? 0);
        $this->answerText = (string)(Answer::query()->where('instance_id', $id)
            ->where('author_id', auth()->id())->orderByDesc('revision')->value('content') ?? '');
        $this->refreshSynthesisDraft();
        $this->dispatch('rka-question-focused');
    }

    public function refreshSynthesisDraft(): void
    {
        $draft = app(\App\Services\RkaPlatform\SynthesisDraftService::class)
            ->prepare($this->instance(),(int)auth()->id());
        $this->synthesisAnswerIds = $draft['answer_ids'];
        $this->synthesisText = $draft['content'];
    }

    public function invite(): void
    {
        $this->validate(['inviteUserId' => 'required|integer', 'inviteDays' => 'required|integer|between:1,30']);
        app(ContributionService::class)->invite($this->instance(), (int)auth()->id(), $this->inviteUserId, $this->inviteDays);
        \Filament\Notifications\Notification::make()->success()->title('Undangan dibuat.')->send();
    }

    public function acceptInvite(int $id): void
    {
        $invite = Invitation::query()->where('organization_id',$this->orgId())
            ->whereHas('instance',fn ($q)=>$q->where('organization_id',$this->orgId())
                ->where('cycle_id',$this->cycle()->id))->findOrFail($id);
        app(ContributionService::class)->accept($invite,(int)auth()->id());
        $this->selectInstance($invite->instance_id);
        \Filament\Notifications\Notification::make()->success()->title('Undangan diterima.')->send();
    }

    public function revokeInvite(int $id): void
    {
        $invite = $this->instance()->invitations()->findOrFail($id);
        app(ContributionService::class)->revoke($invite, (int)auth()->id());
        \Filament\Notifications\Notification::make()->success()->title('Undangan dicabut.')->send();
    }

    public function uploadAnswerEvidence(): void
    {
        $instance = $this->instance();
        $this->validate(['answerEvidenceFile' => 'required|file|mimes:pdf,docx,xlsx,jpg,jpeg,png|max:10240']);
        $this->access()->requireAnswerInstance($instance, (int)auth()->id());
        $answer = Answer::query()->where('instance_id', $instance->id)
            ->where('author_id', auth()->id())->orderByDesc('revision')->firstOrFail();
        app(EvidenceService::class)->upload($answer, (int)auth()->id(), $this->answerEvidenceFile);
        $this->answerEvidenceFile = null;
        \Filament\Notifications\Notification::make()->success()->title('Bukti disimpan secara privat untuk verifikasi.')->send();
    }

    public function verifyEvidence(int $id): void
    {
        $evidence = EvidenceRecord::query()->where('organization_id', $this->orgId())
            ->where('instance_id', $this->instance()->id)->findOrFail($id);
        app(EvidenceService::class)->verify($evidence, (int)auth()->id());
        \Filament\Notifications\Notification::make()->success()->title('Bukti diverifikasi.')->send();
    }

    public function submitAnswer(): void
    {
        $this->validate(['answerText' => 'required|string|max:100000']);
        $answer = app(ContributionService::class)->submitAnswer(
            $this->instance(), (int)auth()->id(), $this->answerText, $this->answerRevision
        );
        $this->answerRevision = $answer->revision;
        if ($this->synthesisText === '' && !$this->synthesisAnswerIds) $this->refreshSynthesisDraft();
        \Filament\Notifications\Notification::make()->success()->title('Jawaban disimpan dengan revisi baru.')->send();
    }

    public function synthesize(): void
    {
        $this->validate(['synthesisText' => 'required|string|max:100000', 'synthesisAnswerIds' => 'required|array|min:1']);
        app(ContributionService::class)->synthesize(
            $this->instance(), (int)auth()->id(), $this->synthesisText, $this->synthesisAnswerIds
        );
        \Filament\Notifications\Notification::make()->success()->title('Sintesis diajukan untuk review.')->send();
    }

    public function verifySynthesis(int $id): void
    {
        $synthesis = $this->instance()->syntheses()->where('organization_id',$this->orgId())->findOrFail($id);
        app(ContributionService::class)->verify($synthesis, (int)auth()->id());
        \Filament\Notifications\Notification::make()->success()->title('Sintesis diverifikasi.')->send();
    }

    /** Financial edits are committed before optional draft preparation. */
    private function prepareFinancialDraft(): void
    {
        try {
            app(FinancialReconciliationService::class)->prepareIfChanged(
                $this->cycle(), (int) auth()->id()
            );
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    public function addBudget(): void
    {
        $this->resetValidation();
        $cycle = $this->cycle();
        $finance = $this->access()->hasRole($cycle->organization_id, (int)auth()->id(), ['owner','admin','finance']);
        $service = app(\App\Services\RkaPlatform\BudgetDraftService::class);
        $input = [
            'lineName' => $this->lineName, 'lineCategory' => $this->lineCategory,
            'lineUnitId' => $this->lineUnitId, 'lineAccountCode' => $this->lineAccountCode,
            'lineGroup' => $this->lineGroup, 'lineSubgroup' => $this->lineSubgroup, 'lineMeasure' => $this->lineMeasure,
            'lineCalculationMode' => $this->lineCalculationMode, 'lineAmount' => $this->lineAmount,
            'lineQuantity' => $this->lineQuantity, 'lineUnitPrice' => $this->lineUnitPrice, 'linePeriods' => $this->linePeriods,
            'lineActivityMode'=>$this->lineActivityMode,'lineActivityMonths'=>$this->lineActivityMonths,
        ];
        $editing = $this->editBudgetDraftId !== null;
        if ($editing) {
            $service->update($cycle, (int) auth()->id(), $this->editBudgetDraftId, $this->editBudgetDraftHash, $input);
            $this->cancelBudgetDraftEdit();
        } else {
            $service->create($cycle, (int) auth()->id(), $input);
            $this->reset('lineName', 'lineAmount', 'linePeriods', 'lineActivityMode', 'lineActivityMonths', 'lineAccountCode', 'lineQuantity', 'lineUnitPrice');
        }
        // Finance refreshes the draft reconciliation; unit submissions stay draft until finance approval.
        if ($finance) $this->prepareFinancialDraft();
        \Filament\Notifications\Notification::make()->success()->title($editing ? 'Koreksi draf disimpan.' : 'Baris anggaran draft dibuat.')->send();
    }

    public function beginBudgetDraftEdit(int $id): void
    {
        $cycle = $this->cycle();
        $line = app(\App\Services\RkaPlatform\BudgetDraftService::class)->editable($cycle, (int) auth()->id(), $id);
        $detail = \App\Services\RkaPlatform\BudgetDetail::effective($line->metadata, $line->amount);
        $this->editBudgetDraftId = (int) $line->id;
        $this->editBudgetDraftHash = \App\Services\RkaPlatform\BudgetDraftService::fingerprint($line);
        $this->lineName = $line->name;
        $this->lineCategory = $line->category;
        $this->lineUnitId = $line->unit_id;
        $this->lineAccountCode = $line->account_code ?? '';
        $this->lineGroup = $detail['group'];
        $this->lineSubgroup = $detail['subgroup'];
        $this->lineMeasure = $detail['measure'];
        $this->lineCalculationMode = $detail['quantity'] === '' ? 'manual' : 'quantity_price';
        $this->lineQuantity = $detail['quantity'];
        $this->lineUnitPrice = $detail['unit_price'];
        $this->lineAmount = $line->amount;
        $this->linePeriods = \App\Services\RkaPlatform\BudgetPeriodPlan::read($cycle, $line->period_amounts, $line->amount) ?? ($line->period_amounts ?? []);
        $raw = $line->metadata[\App\Services\RkaPlatform\BudgetActivityPlan::KEY] ?? null;
        $this->lineActivityMode = $raw === null ? 'none' : 'explicit';
        $this->lineActivityMonths = \App\Services\RkaPlatform\BudgetActivityPlan::read($cycle,$raw) ?? [];

        $this->resetValidation();
        $this->dispatch('rka-budget-draft-editing');
    }

    public function cancelBudgetDraftEdit(): void
    {
        $this->reset('editBudgetDraftId','editBudgetDraftHash','lineName','lineCategory','lineUnitId','lineAmount','linePeriods','lineActivityMode','lineActivityMonths',
            'lineAccountCode','lineGroup','lineSubgroup','lineMeasure','lineCalculationMode','lineQuantity','lineUnitPrice');
        $this->resetValidation();
    }

    private function filterBudgetDraftList($query): void
    {
        $search = trim(mb_substr($this->budgetDraftSearch, 0, 180));
        if ($search !== '') {
            $query->where(fn ($q) => $q->where('name','like','%'.$search.'%')->orWhere('account_code','like','%'.$search.'%'));
        }
    }

    public function calculatedLineAmount(): ?string
    {
        if ($this->lineCalculationMode !== 'quantity_price') return null;
        try {
            return \App\Services\RkaPlatform\BudgetDetail::amount('quantity_price', '', $this->lineQuantity, $this->lineUnitPrice);
        } catch (ValidationException) {
            return null;
        }
    }

    public function updatedBudgetFile(): void
    {
        $this->budgetImportPreview = [];
        $this->resetValidation('budgetFile');
    }

    public function updatedBudgetImportUnitId(): void
    {
        $this->budgetImportPreview = [];
        $this->resetValidation();
    }

    public function downloadBudgetTemplate()
    {
        return app(\App\Services\RkaPlatform\BudgetSpreadsheetImporter::class)
            ->template($this->cycle(), (int) auth()->id(), $this->budgetImportUnitId);
    }

    public function previewBudgetImport(): void
    {
        $this->budgetImportPreview = [];
        $this->resetValidation();
        $cycle = $this->cycle();
        $this->access()->requireRole($cycle->organization_id, (int) auth()->id(), ['owner','admin','finance','unit_manager']);
        $this->validate(['budgetFile' => 'required|file|mimes:xlsx|max:5120']);
        $this->budgetImportPreview = app(\App\Services\RkaPlatform\BudgetSpreadsheetImporter::class)
            ->preview($cycle, (int) auth()->id(), $this->budgetImportUnitId, $this->budgetFile);
    }

    public function commitBudgetImport(): void
    {
        $cycle = $this->cycle();
        $this->access()->requireRole($cycle->organization_id, (int) auth()->id(), ['owner','admin','finance','unit_manager']);
        $this->resetValidation();
        $this->validate(['budgetFile' => 'required|file|mimes:xlsx|max:5120']);
        $count = app(\App\Services\RkaPlatform\BudgetSpreadsheetImporter::class)
            ->commit($cycle, (int) auth()->id(), $this->budgetImportUnitId, $this->budgetFile,
                $this->budgetImportPreview['fingerprint'] ?? '');
        $this->reset('budgetFile', 'budgetImportPreview');
        if ($this->access()->hasRole($cycle->organization_id, (int) auth()->id(), ['owner','admin','finance'])) {
            $this->prepareFinancialDraft();
        }
        \Filament\Notifications\Notification::make()->success()->title($count.' rincian anggaran diimpor sebagai draf.')->send();
    }

    public function beginPoolRevision(int $id): void
    {
        $cycle = $this->cycle();
        $this->access()->requireRole($cycle->organization_id, (int) auth()->id(), ['owner','admin','finance']);
        app(SharedPoolRevisionService::class)->assertOpen($cycle);
        $pool = SharedPool::where('organization_id', $cycle->organization_id)->where('cycle_id', $cycle->id)
            ->where('status', 'approved')->findOrFail($id);
        $consent = app(\App\Services\RkaPlatform\SharedPoolUnitConsentService::class);
        $consent->requireAll($pool, $cycle);
        $affected = $consent->affectedUnitIds($pool);
        $this->poolRevisionId = $pool->id;
        $this->poolRevisionHash = $consent->allocationHash($pool);
        $this->poolCode = $pool->code;
        $this->poolName = $pool->name;
        $this->poolAmount = (string) $pool->amount;
        $this->poolMethod = $pool->method;
        $this->poolDrivers = array_intersect_key($pool->drivers, array_flip($affected));
        $this->poolRevisionReason = '';
        $this->resetValidation();
        $this->dispatch('rka-sharing-revision-editing');
    }

    public function resetPoolForm(): void
    {
        $this->reset('poolRevisionId', 'poolRevisionHash', 'poolRevisionReason',
            'poolCode', 'poolName', 'poolAmount', 'poolMethod', 'poolDrivers');
        $this->resetValidation();
    }

    public function withdrawPoolRevision(int $poolId, int $revisionId): void
    {
        $this->resetValidation('poolRevision');
        app(SharedPoolRevisionService::class)->withdraw($this->cycle(), $poolId, $revisionId, (int) auth()->id());
        \Filament\Notifications\Notification::make()->success()->title('Revisi dihentikan. Alokasi disetujui dipulihkan.')->send();
    }

    public function focusSharingPool(int $id): void
    {
        $cycle = $this->cycle();
        $this->access()->requireRole($cycle->organization_id, (int) auth()->id(), ['owner','admin','finance']);
        SharedPool::where('organization_id', $cycle->organization_id)->where('cycle_id', $cycle->id)
            ->where('status', 'draft')->where('created_by', '!=', auth()->id())->findOrFail($id);
        $this->dispatch('rka-sharing-pool-focused', id: $id);
    }

    public function createPool(): void
    {
        $this->access()->requireRole($this->orgId(), (int)auth()->id(), ['owner','admin','finance']);
        $cycle = $this->cycle();
        if ($cycle->status !== 'draft') throw ValidationException::withMessages(['cycle' => 'Siklus sudah ditutup.']);
        if ($this->poolRevisionId !== null) {
            $this->validate(['poolAmount' => 'required|string|max:18', 'poolMethod' => 'required|in:equal,weighted',
                'poolDrivers' => 'required|array', 'poolDrivers.*' => 'nullable|numeric|min:0',
                'poolRevisionReason' => 'required|string|min:5|max:1000']);
            app(SharedPoolRevisionService::class)->submit($cycle, $this->poolRevisionId, (int) auth()->id(),
                $this->poolAmount, $this->poolMethod, $this->poolDrivers, $this->poolRevisionReason, $this->poolRevisionHash);
            $this->resetPoolForm();
            \Filament\Notifications\Notification::make()->success()->title('Revisi diajukan. Alokasi lama tetap menjadi acuan.')->send();
            return;
        }
        $this->validate(['poolName' => 'required|max:160', 'poolCode' => 'required|max:70',
            'poolAmount' => 'required|numeric|min:0', 'poolMethod' => 'required|in:equal,weighted']);
        $drivers = array_filter($this->poolDrivers, fn ($value) => is_numeric($value) && (float)$value > 0);
        if (!$drivers) throw ValidationException::withMessages(['poolDrivers' => 'Pilih minimal satu unit penerima.']);
        DB::transaction(function () use ($cycle, $drivers) {
            $cycle = Cycle::where('organization_id', $cycle->organization_id)->whereKey($cycle->id)->lockForUpdate()->firstOrFail();
            app(SharedPoolRevisionService::class)->assertOpen($cycle);
            $pool = SharedPool::create([
                'organization_id' => $cycle->organization_id, 'cycle_id' => $cycle->id,
                'name' => $this->poolName, 'code' => $this->poolCode,
                'amount' => $this->poolAmount, 'method' => $this->poolMethod, 'drivers' => $drivers,
                'created_by' => auth()->id(),
            ]);
            app(SharedCostAllocator::class)->saveDraft($pool, (int)auth()->id(), $this->access(), $this->audit());
        }, 3);
        $this->poolName = $this->poolCode = $this->poolAmount = '';
        $this->poolDrivers = [];
        $this->prepareFinancialDraft();
        \Filament\Notifications\Notification::make()->success()->title('Alokasi draft dihitung.')->send();
    }

    public function focusBudgetImportReview(int $unitId): void
    {
        $cycle = $this->cycle();
        $review = app(\App\Services\RkaPlatform\BudgetImportReview::class)->preview($cycle, (int) auth()->id(), $unitId);
        $this->reviewImportUnitId = $unitId;
        $this->reviewImportFingerprint = $review['fingerprint'];
        $this->resetValidation();
        $this->dispatch('rka-budget-import-review-focused');
    }

    public function approveBudgetImport(): void
    {
        $cycle = $this->cycle();
        $this->access()->requireRole($cycle->organization_id, (int) auth()->id(), ['owner','admin','finance']);
        if (!$this->reviewImportUnitId) {
            throw ValidationException::withMessages(['importReview' => 'Buka tugas review anggaran impor terlebih dahulu.']);
        }
        $this->resetValidation();
        $count = app(\App\Services\RkaPlatform\BudgetImportReview::class)
            ->approve($cycle, (int) auth()->id(), $this->reviewImportUnitId, $this->reviewImportFingerprint);
        $this->reset('reviewImportUnitId','reviewImportFingerprint');
        $this->prepareFinancialDraft();
        \Filament\Notifications\Notification::make()->success()->title($count.' rincian anggaran disetujui.')->send();
    }

    public function focusBudgetReview(int $id): void
    {
        $orgId = $this->orgId();
        $reviewer = (int) auth()->id();
        $this->access()->requireRole($orgId, $reviewer, ['owner', 'admin', 'finance']);
        $cycle = $this->cycle();
        abort_unless($cycle->status === 'draft', 404);

        $budget = BudgetLine::query()->where('organization_id', $orgId)
            ->where('cycle_id', $cycle->id)->where('status', 'draft')
            ->independentOf($reviewer)->findOrFail($id);
        $this->reviewBudgetId = (int) $budget->id;
        $this->dispatch('rka-budget-review-focused', id: $this->reviewBudgetId);
    }

    public function updatedBudgetSimulationActivityOnly(): void
    {
        $this->reset('budgetSimulationDestination','budgetSimulationLines','budgetSimulationSearch','budgetSimulationResult','budgetRevisionReason');
        $this->resetValidation();
    }

    public function updatedBudgetSimulationUnit(): void
    {
        $this->reset('budgetSimulationDestination', 'budgetSimulationLines', 'budgetSimulationSearch', 'budgetSimulationResult', 'budgetRevisionReason');
        $this->resetValidation(['budgetSimulation', 'budgetSimulationUnit', 'budgetSimulationDestination', 'budgetSimulationLines.*', 'budgetRevision']);
    }

    public function updatedBudgetSimulationDestination(): void
    {
        $this->reset('budgetSimulationLines', 'budgetSimulationSearch', 'budgetSimulationResult', 'budgetRevisionReason');
        $this->resetValidation(['budgetSimulation', 'budgetSimulationDestination', 'budgetSimulationLines.*', 'budgetRevision']);
    }

    private function simulationDestination(): ?int
    {
        return $this->budgetSimulationDestination === '' ? null : (int) $this->budgetSimulationDestination;
    }

    public function updatedBudgetSimulationLines($value = null, ?string $key = null): void
    {
        $this->reset('budgetSimulationResult');
        $this->resetValidation(['budgetSimulation', 'budgetSimulationLines.*']);
        if (!preg_match('/^([01])\.id$/D', $key ?? '', $match)) return;

        $index = (int) $match[1];
        $id = is_string($value) || is_int($value) ? (string) $value : '';
        $this->budgetSimulationLines[$index] = ['id' => $id, 'amount' => ''];
        if (!preg_match('/^[1-9][0-9]{0,17}$/D', $id)) return;

        $cycle = $this->cycle();
        $this->access()->requireRole($cycle->organization_id, (int) auth()->id(), ['owner','admin','finance']);
        $unit = $index === 1 && $this->simulationDestination() !== null
            ? $this->simulationDestination() : (int) $this->budgetSimulationUnit;
        $line = BudgetLine::where('organization_id', $cycle->organization_id)
            ->where('cycle_id', $cycle->id)->where('unit_id', $unit)
            ->where('status', 'approved')->find($id);
        if (!$line) return;
        if ($this->budgetSimulationActivityOnly) {
            $months = \App\Services\RkaPlatform\BudgetActivityPlan::read($cycle,$line->metadata[\App\Services\RkaPlatform\BudgetActivityPlan::KEY] ?? null);
            $this->budgetSimulationLines[$index]['activity_mode'] = 'explicit';
            $this->budgetSimulationLines[$index]['activity_months'] = $months ?? [];
            return;
        }
        $periods = \App\Services\RkaPlatform\BudgetPeriodPlan::read($cycle, $line->period_amounts, $line->amount);
        if ($periods !== null && $this->simulationDestination() === null) {
            $this->budgetSimulationLines[$index]['periods'] = $periods;
        }
    }

    public function simulateBudgetChanges(): void
    {
        $this->reset('budgetSimulationResult');
        $this->validate([
            'budgetSimulationUnit' => 'required|integer|min:1',
            'budgetSimulationDestination' => 'nullable|integer|min:1|different:budgetSimulationUnit',
            'budgetSimulationLines' => 'required|array|max:2',
            'budgetSimulationLines.*' => 'required|array:id,amount,periods,month,activity_mode,activity_months',
            'budgetSimulationLines.*.id' => 'nullable|string|max:18',
            'budgetSimulationLines.*.amount' => 'nullable|string|max:32',
            'budgetSimulationLines.*.periods' => 'nullable|array|max:24',
            'budgetSimulationLines.*.periods.*' => 'nullable|string|max:18',
            'budgetSimulationLines.*.month' => 'nullable|string|max:7',
            'budgetSimulationLines.*.activity_mode' => 'sometimes|in:none,budget,explicit',
            'budgetSimulationLines.*.activity_months' => 'sometimes|array|max:24',
            'budgetSimulationLines.*.activity_months.*' => 'string|max:7',
        ]);

        $this->budgetSimulationResult = app(\App\Services\RkaPlatform\BudgetChangePreview::class)->preview(
            $this->cycle(), (int) auth()->id(), (int) $this->budgetSimulationUnit, $this->budgetSimulationLines, $this->simulationDestination(), $this->budgetSimulationActivityOnly,
        );
        $this->dispatch('rka-budget-simulated');
    }

    public function submitBudgetRevision(): void
    {
        $this->access()->requireRole($this->orgId(), (int) auth()->id(), ['owner', 'admin', 'finance']);
        $this->validate([
            'budgetSimulationUnit' => 'required|integer|min:1',
            'budgetSimulationDestination' => 'nullable|integer|min:1|different:budgetSimulationUnit',
            'budgetSimulationLines' => 'required|array|max:2',
            'budgetSimulationLines.*' => 'required|array:id,amount,periods,month,activity_mode,activity_months',
            'budgetSimulationLines.*.id' => 'nullable|string|max:18',
            'budgetSimulationLines.*.amount' => 'nullable|string|max:32',
            'budgetSimulationLines.*.periods' => 'nullable|array|max:24',
            'budgetSimulationLines.*.periods.*' => 'nullable|string|max:18',
            'budgetSimulationLines.*.month' => 'nullable|string|max:7',
            'budgetSimulationLines.*.activity_mode' => 'sometimes|in:none,budget,explicit',
            'budgetSimulationLines.*.activity_months' => 'sometimes|array|max:24',
            'budgetSimulationLines.*.activity_months.*' => 'string|max:7',
            'budgetRevisionReason' => 'required|string|min:5|max:1000',
        ]);
        app(BudgetRevisionService::class)->submit($this->cycle(), (int) auth()->id(),
            (int) $this->budgetSimulationUnit, $this->budgetSimulationLines, $this->budgetSimulationResult,
            $this->budgetRevisionReason, $this->simulationDestination(), $this->budgetSimulationActivityOnly);
        $this->reset('budgetSimulationResult', 'budgetRevisionReason', 'budgetSimulationLines');
        $this->dispatch('rka-budget-revision-submitted');
        \Filament\Notifications\Notification::make()->success()->title('Revisi diajukan. Anggaran belum berubah.')->send();
    }

    public function decideBudgetRevision(int $id, string $decision): void
    {
        $this->resetValidation('budgetRevision');
        app(BudgetRevisionService::class)->decide($this->cycle(), $id, (int) auth()->id(), $decision);
        $this->reset('budgetSimulationResult');
        \Filament\Notifications\Notification::make()->success()->title(match ($decision) {
            'approved' => 'Revisi diterapkan. Rekonsiliasi baru perlu diverifikasi.',
            'rejected' => 'Revisi ditolak.',
            'cancelled' => 'Pengajuan dibatalkan.',
        })->send();
    }

    public function focusBudgetRevision(int $id): void
    {
        $cycle = $this->cycle();
        $this->access()->requireRole($cycle->organization_id, (int) auth()->id(), ['owner', 'admin', 'finance']);
        BudgetRevision::forCycle($cycle)->where('status', 'pending')->where('requested_by', '!=', auth()->id())->findOrFail($id);
        $this->dispatch('rka-budget-revision-focused', id: $id);
    }

    public function loadMoreBudgetRevisions(): void
    {
        $this->access()->requireRole($this->orgId(), (int) auth()->id(), ['owner', 'admin', 'finance']);
        $this->budgetRevisionHistoryLimit += 20;
    }

    public function approveBudget(int $id, string $expected = ''): void
    {
        $line = BudgetLine::query()->where('organization_id', $this->orgId())
            ->where('cycle_id', $this->cycle()->id)->findOrFail($id);
        app(FinancialApprovalService::class)->approveBudget($line, (int)auth()->id(), $expected);
        $this->prepareFinancialDraft();
        \Filament\Notifications\Notification::make()->success()->title('Anggaran disetujui.')->send();
    }

    public function approvePool(int $id, ?int $version = null): void
    {
        $pool = SharedPool::query()->where('organization_id', $this->orgId())
            ->where('cycle_id', $this->cycle()->id)->findOrFail($id);
        app(FinancialApprovalService::class)->approvePool($pool, (int)auth()->id(), $version);
        $this->prepareFinancialDraft();
        \Filament\Notifications\Notification::make()->success()->title('Alokasi disetujui.')->send();
    }

    public function proposeSharingImpact(): void
    {
        $this->access()->requireRole($this->orgId(), (int)auth()->id(), ['owner','admin','finance']);
        $this->validate([
            'impactPoolId' => 'required|integer',
            'impactChangeType' => 'required|in:baseline,routine,parameters,transfer',
            'impactTier' => 'required|in:inform,review,approve',
            'impactReason' => 'required|string|min:20|max:3000',
            'impactDueAt' => 'nullable|date',
        ]);
        $pool = SharedPool::where('organization_id',$this->orgId())
            ->where('cycle_id',$this->cycle()->id)->findOrFail($this->impactPoolId);
        app(SharingImpactGovernance::class)->propose($pool, (int)auth()->id(),
            $this->impactChangeType, $this->impactTier, $this->impactReason, $this->impactDueAt);
        $this->impactReason = '';
        \Filament\Notifications\Notification::make()->success()->title('Penilaian dampak diajukan; penilai independen wajib mengesahkan.')->send();
    }

    public function approveSharingImpact(int $id): void
    {
        $impact = DB::table('rka_shared_pool_impact_assessments')
            ->where('organization_id',$this->orgId())->where('cycle_id',$this->cycle()->id)
            ->where('id',$id)->first();
        if (!$impact) abort(404);
        $pool = SharedPool::where('organization_id',$this->orgId())
            ->where('cycle_id',$this->cycle()->id)->findOrFail($impact->pool_id);
        app(SharingImpactGovernance::class)->approveAssessment($pool, $id, (int)auth()->id());
        \Filament\Notifications\Notification::make()->success()->title('Penilaian dampak telah disahkan.')->send();
    }

    public function proposeSharingReviewEscalation(): void
    {
        $this->validate([
            'reviewEscalationPoolId' => 'required|integer',
            'reviewEscalationUnitId' => 'required|integer',
            'reviewEscalationReason' => 'required|string|min:20|max:3000',
        ]);
        $pool = SharedPool::where('organization_id',$this->orgId())
            ->where('cycle_id',$this->cycle()->id)->findOrFail($this->reviewEscalationPoolId);
        app(SharingImpactGovernance::class)->proposeEscalation($pool,
            $this->reviewEscalationUnitId, (int)auth()->id(), $this->reviewEscalationReason);
        $this->reviewEscalationReason = '';
        \Filament\Notifications\Notification::make()->success()->title('Eskalasi review diajukan; perlu pengesah independen.')->send();
    }

    public function approveSharingReviewEscalation(int $id): void
    {
        $escalation = DB::table('rka_shared_pool_escalations')
            ->where('organization_id',$this->orgId())->where('cycle_id',$this->cycle()->id)
            ->where('id',$id)->first();
        if (!$escalation) abort(404);
        $pool = SharedPool::where('organization_id',$this->orgId())
            ->where('cycle_id',$this->cycle()->id)->findOrFail($escalation->pool_id);
        app(SharingImpactGovernance::class)->approveEscalation($pool,$id,(int)auth()->id());
        \Filament\Notifications\Notification::make()->success()->title('Eskalasi disahkan dengan dua pengambil keputusan.')->send();
    }

    public function consentSharedPool(int $id, ?int $version = null): void
    {
        $pool = SharedPool::query()->where('organization_id', $this->orgId())
            ->where('cycle_id', $this->cycle()->id)->findOrFail($id);
        app(\App\Services\RkaPlatform\SharedPoolUnitConsentService::class)
            ->sign($pool, (int)auth()->id(), $version);
        \Filament\Notifications\Notification::make()->success()->title('Persetujuan unit untuk versi alokasi ini tercatat.')->send();
    }

    public function importJournal(): void
    {
        $this->validate(['journalFile' => 'required|file|mimes:xlsx|max:10240', 'journalSource' => 'required|max:60']);
        try {
            $mapping = json_decode($this->journalMappingJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw ValidationException::withMessages(['journalMappingJson' => 'Format mapping JSON tidak valid.']);
        }
        if (!is_array($mapping)) throw ValidationException::withMessages(['journalMappingJson' => 'Mapping harus objek JSON.']);
        $batch = app(JournalSpreadsheetImporter::class)->import(
            $this->orgId(), (int)auth()->id(), $this->journalFile, $this->journalSource, $mapping
        );
        $this->journalFile = null;
        $this->prepareFinancialDraft();
        \Filament\Notifications\Notification::make()->success()->title('Batch XLSX diterima: '.$batch->id.' (status staged).')->send();
    }

    public function draftJournalMapping(): void
    {
        $this->validate([
            'mappingSource' => 'required|regex:/^[a-zA-Z0-9_.-]{2,60}$/',
            'mappingAccount' => 'required|string|max:255',
            'mappingClass' => 'required|in:income,expense,internal_income,internal_expense,clearing,non_pnl',
            'mappingUnitId' => 'nullable|integer',
            'mappingCategory' => 'nullable|string|max:80',
        ]);
        app(FinancialReconciliationService::class)->createMapping(
            $this->cycle(), (int)auth()->id(), $this->mappingSource, $this->mappingAccount,
            $this->mappingClass, $this->mappingUnitId, null, null,
            trim($this->mappingCategory) ?: null
        );
        $this->mappingAccount = '';
        \Filament\Notifications\Notification::make()->success()->title('Mapping tersimpan sebagai draft dan menunggu reviewer independen.')->send();
    }

    public function approveJournalMapping(int $id): void
    {
        $row = DB::table('rka_journal_account_mappings')->where('organization_id',$this->orgId())
            ->where('cycle_id', $this->cycle()->id)->where('id',$id)->first();
        if (!$row) abort(404);
        app(FinancialReconciliationService::class)->approveMapping($this->orgId(), $id, (int)auth()->id());
        $this->prepareFinancialDraft();
        \Filament\Notifications\Notification::make()->success()->title('Mapping diaktifkan.')->send();
    }

    public function verifyJournalBatch(int $id): void
    {
        $batch = JournalBatch::where('organization_id', $this->orgId())->findOrFail($id);
        app(FinancialReconciliationService::class)->verifyBatch($batch, (int)auth()->id());
        $this->prepareFinancialDraft();
        \Filament\Notifications\Notification::make()->success()->title('Integritas sumber batch diverifikasi; draf rekonsiliasi disiapkan otomatis.')->send();
    }

    public function toggleMonev(): void
    {
        $cycle = $this->cycle();
        $this->access()->requireRole($cycle->organization_id, (int) auth()->id(), ['owner', 'admin', 'finance']);
        $this->monevOpen = !$this->monevOpen;
    }

    public function prepareReconciliation(): void
    {
        $id = app(FinancialReconciliationService::class)->prepare($this->cycle(), (int)auth()->id());
        \Filament\Notifications\Notification::make()->success()->title('Laporan rekonsiliasi #'.$id.' tersimpan. Periksa blocker sebelum mengesahkan.')->send();
    }

    public function verifyReconciliation(int $id): void
    {
        app(FinancialReconciliationService::class)->verify($this->cycle(), $id, (int)auth()->id());
        \Filament\Notifications\Notification::make()->success()->title('Snapshot rekonsiliasi diverifikasi secara independen.')->send();
    }

    public function updateCycleCloseRisk(): void
    {
        $this->managers();
        $this->validate(['cycleCloseRisk' => 'required|in:normal,high']);
        $cycle = $this->cycle();
        if ($cycle->status !== 'draft') {
            throw ValidationException::withMessages(['cycleCloseRisk' => 'Risiko closing tidak boleh diubah setelah closing.']);
        }
        DB::transaction(function () use ($cycle) {
            $locked = Cycle::where('organization_id', $cycle->organization_id)
                ->whereKey($cycle->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'draft') {
                throw ValidationException::withMessages(['cycleCloseRisk' => 'Siklus sudah ditutup.']);
            }
            $settings = $locked->settings ?? [];
            $settings['close_risk'] = $this->cycleCloseRisk;
            $locked->update(['settings' => $settings]);
            $this->audit()->record($locked->organization_id, (int)auth()->id(),
                'cycle.closing_risk_updated', 'cycle', $locked->id, ['risk' => $this->cycleCloseRisk]);
        });
        $this->prepareFinancialDraft();
        \Filament\Notifications\Notification::make()->success()->title('Risiko closing disimpan; draf rekonsiliasi diperbarui otomatis.')->send();
    }

    public function proposeClosingPolicy(): void
    {
        $this->managers();
        $this->validate([
            'policyAction' => 'required|in:cycle.close,cycle.reopen',
            'policyRisk' => 'required|in:normal,high',
        ]);
        try { $steps = json_decode($this->policyStepsJson, true, 512, JSON_THROW_ON_ERROR); }
        catch (\JsonException $e) {
            throw ValidationException::withMessages(['policyStepsJson' => 'Tahapan approval harus JSON yang valid.']);
        }
        if (!is_array($steps)) throw ValidationException::withMessages(['policyStepsJson' => 'Gunakan array tahapan approval.']);
        app(FinancialClosingService::class)->proposePolicy(
            $this->orgId(), (int)auth()->id(), $this->policyAction, $steps, $this->policyRisk
        );
        \Filament\Notifications\Notification::make()->success()->title('Kebijakan draft dibuat dan memerlukan aktivasi terpisah.')->send();
    }

    public function activateClosingPolicy(int $id): void
    {
        $policy = ApprovalPolicy::where('organization_id',$this->orgId())->findOrFail($id);
        app(FinancialClosingService::class)->activatePolicy($policy, (int)auth()->id());
        \Filament\Notifications\Notification::make()->success()->title('Kebijakan closing diaktifkan.')->send();
    }

    public function submitCycleApproval(string $action): void
    {
        if (!in_array($action, ['cycle.close','cycle.reopen'], true)) abort(404);
        $this->validate(['cycleApprovalReason' => 'required|string|min:10|max:3000']);
        app(FinancialClosingService::class)->request(
            $this->cycle(), (int)auth()->id(), $action, $this->cycleApprovalReason
        );
        $this->cycleApprovalReason = '';
        \Filament\Notifications\Notification::make()->success()->title('Permintaan closing/reopen diajukan ke tahap persetujuan pertama.')->send();
    }

    public function decideCycleApproval(int $id, bool $approve): void
    {
        $req = ApprovalRequest::where('organization_id',$this->orgId())
            ->where('subject_type','cycle')->where('subject_id',$this->cycle()->id)->findOrFail($id);
        if (!$approve) $this->validate(['approvalDecisionReason' => 'required|string|min:10|max:2000']);
        app(FinancialClosingService::class)->decide(
            $req, (int)auth()->id(), $approve, $approve ? '' : $this->approvalDecisionReason
        );
        $this->approvalDecisionReason = '';
        \Filament\Notifications\Notification::make()->success()->title('Keputusan persetujuan dicatat.')->send();
    }

    public function raiseSharingDispute(): void
    {
        $this->validate([
            'disputePoolId' => 'required|integer', 'disputeUnitId' => 'required|integer',
            'disputeReason' => 'required|string|min:10|max:2000',
        ]);
        app(FinancialClosingService::class)->raiseDispute(
            $this->cycle(), (int)auth()->id(), $this->disputePoolId, $this->disputeUnitId,
            $this->disputeReason
        );
        $this->disputeReason = '';
        \Filament\Notifications\Notification::make()->success()->title('Sengketa tercatat; closing tertahan sampai diselesaikan.')->send();
    }

    public function resolveSharingDispute(int $id): void
    {
        $this->validate(['disputeResolution' => 'required|string|min:10|max:2000']);
        app(FinancialClosingService::class)->resolveDispute(
            $this->cycle(), $id, (int)auth()->id(), $this->disputeResolution
        );
        $this->disputeResolution = '';
        \Filament\Notifications\Notification::make()->success()->title('Resolusi sengketa tercatat untuk audit.')->send();
    }

    public function proposeMaterialityPolicy(): void
    {
        $this->validate([
            'materialityAmount' => 'required|numeric|gt:0',
            'materialityBasisPoints' => 'required|integer|min:1|max:10000',
        ]);
        app(MaterialityExceptionService::class)->propose(
            $this->cycle(), (int)auth()->id(), $this->materialityAmount, (int)$this->materialityBasisPoints
        );
        \Filament\Notifications\Notification::make()->success()->title('Kebijakan materialitas dibuat sebagai draft. Minta aktivasi independen.')->send();
    }

    public function activateMaterialityPolicy(int $id): void
    {
        app(MaterialityExceptionService::class)->activate($this->cycle(), $id, (int)auth()->id());
        \Filament\Notifications\Notification::make()->success()->title('Batas materialitas disahkan.')->send();
    }

    public function requestMaterialityException(): void
    {
        $this->validate([
            'exceptionBudgetId' => 'required|integer', 'exceptionReason' => 'required|string|min:10|max:2000',
        ]);
        app(MaterialityExceptionService::class)->request(
            $this->cycle(), $this->exceptionBudgetId, (int)auth()->id(), $this->exceptionReason
        );
        $this->exceptionReason = '';
        \Filament\Notifications\Notification::make()->success()->title('Pengecualian administratif menunggu persetujuan.')->send();
    }

    public function approveMaterialityException(int $id): void
    {
        app(MaterialityExceptionService::class)->approve($this->cycle(), $id, (int)auth()->id());
        \Filament\Notifications\Notification::make()->success()->title('Pengecualian tercatat dan dibatasi kebijakan materialitas.')->send();
    }

    public function createTemplate(): void
    {
        $this->managers();
        $this->validate(['templateName' => 'required|max:160', 'templateSections' => 'required|string|max:20000']);
        $titles = array_values(array_filter(array_map('trim', preg_split('/\R/u', $this->templateSections))));
        if (!$titles || count($titles) > 100) throw ValidationException::withMessages(['templateSections' => '1–100 judul bagian diperlukan.']);
        $sections = [];
        $blockTypes = ['NARASI' => 'narrative', 'KONSOLIDASI' => 'consolidated',
            'ANGGARAN' => 'unit_budget', 'KPI' => 'unit_budget', 'SHARING' => 'shared_cost', 'REKONSILIASI' => 'reconciliation'];
        foreach ($titles as $i => $line) {
            $parts = array_map('trim', explode('|', $line, 2));
            $blockType = count($parts) === 2 ? ($blockTypes[strtoupper($parts[0])] ?? null) : 'narrative';
            if ($blockType === null || trim(count($parts) === 2 ? $parts[1] : $parts[0]) === '') {
                throw ValidationException::withMessages(['templateSections' => 'Jenis blok atau judul bagian tidak valid.']);
            }
            $sections[] = [
                'code' => 's'.($i+1), 'title' => count($parts) === 2 ? $parts[1] : $parts[0],
                'block_type' => $blockType, 'required' => true,
            ];
        }
        $template = BookTemplate::create([
            'organization_id' => $this->orgId(), 'name' => $this->templateName, 'sections' => $sections,
        ]);
        $this->newTemplateId = $template->id;
        $this->audit()->record($this->orgId(), (int)auth()->id(), 'template.created', 'book_template', $template->id);
        \Filament\Notifications\Notification::make()->success()->title('Template dibuat tanpa isi contoh organisasi.')->send();
    }

    public function createBook(): void
    {
        $this->access()->requireRole($this->orgId(), (int)auth()->id(), ['owner','admin','editor']);
        $this->validate(['newTemplateId' => 'required|integer', 'bookTitle' => 'required|max:160', 'bookKind' => 'required|in:planning,closing']);
        $book = app(\App\Services\RkaPlatform\BookDraftFactory::class)->fromTemplate(
            $this->cycle(),(int)auth()->id(),$this->newTemplateId,$this->bookTitle,$this->bookKind);
        $this->openCreatedBook($book);
        $this->bookTitle = '';
        \Filament\Notifications\Notification::make()->success()->title('Draft buku dibuat.')->send();
    }

    public function createStandardPlanningBook(): void
    {
        $book = app(\App\Services\RkaPlatform\BookDraftFactory::class)->standard($this->cycle(),(int)auth()->id());
        $this->openCreatedBook($book);
        \Filament\Notifications\Notification::make()->success()->title('Draf Buku RKA standar siap dibuka.')->send();
    }

    private function openCreatedBook(Book $book): void
    {
        $this->bookId = $book->id;
        $this->sectionId = null;
        $this->sectionContent = '';
        $this->resetValidation();
    }

    public function selectBook(int $id): void
    {
        $book = Book::query()->where('organization_id', $this->orgId())
            ->where('cycle_id', $this->cycle()->id)->findOrFail($id);
        $this->access()->requireRole($book->organization_id, (int)auth()->id(),
            ['owner','admin','editor','reviewer','publisher']);
        $this->bookId = $id; $this->sectionId = null;
        $this->sectionContent = '';
        $this->resetValidation();
    }

    public function focusBookSection(int $id): void
    {
        $org = $this->orgId();
        $cycle = $this->cycle();
        $this->access()->requireRole($org,(int)auth()->id(),['owner','admin','editor','reviewer']);
        $section = \App\Models\RkaPlatform\BookSection::whereHas('book',fn ($q) => $q->where('organization_id',$org)
            ->where('cycle_id',$cycle->id)->where('status','draft'))->findOrFail($id);
        $this->selectBook($section->book_id);
        $this->selectSection($section->id);
        $this->dispatch('rka-book-task-focused',id:'rka-book-section-'.$section->id);
    }

    public function focusBookPublication(int $id): void
    {
        $this->access()->requireRole($this->orgId(),(int)auth()->id(),['owner','publisher']);
        $this->selectBook($id);
        $this->dispatch('rka-book-task-focused',id:'rka-book-publication');
    }

    public function selectSection(int $id): void
    {
        $section = $this->book()->sections()->findOrFail($id);
        $this->sectionId = $section->id;
        $this->sectionContent = $section->content ?? '';
    }

    public function saveSection(): void
    {
        $section = $this->book()->sections()->findOrFail($this->sectionId);
        $this->validate(['sectionContent' => 'required|string|max:1000000']);
        app(BookPublishingService::class)->saveSection($section, (int)auth()->id(), $this->sectionContent);
        \Filament\Notifications\Notification::make()->success()->title('Bagian dikirim ke review.')->send();
    }

    public function approveSection(int $id, ?string $expected = null): void
    {
        $this->resetValidation();
        $section = $this->book()->sections()->findOrFail($id);
        app(BookPublishingService::class)->approveSection($section, (int)auth()->id(), $expected);
        \Filament\Notifications\Notification::make()->success()->title('Bagian disetujui.')->send();
    }

    public function publishBook(?string $expected = null): void
    {
        $this->resetValidation();
        app(BookPublishingService::class)->publish($this->book(), (int)auth()->id(), $expected);
        \Filament\Notifications\Notification::make()->success()->title('Snapshot Buku RKA telah diterbitkan.')->send();
    }

    protected function getViewData(): array
    {
        $memberships = Membership::query()->where('user_id', auth()->id())->where('active', true)->get();
        $organizations = Organization::query()->whereIn('id', $memberships->pluck('organization_id'))->orderBy('name')->get();
        $data = [
            'organizations' => $organizations,
            'canBootstrap' => auth()->user()->hasAnyRole(['superadmin','admin-keuangan']),
            'org' => null, 'isManager' => false, 'isFinance' => false,
            'isInstanceOwner' => false, 'canAnswer' => false, 'canReview' => false,
            'canEditBook' => false, 'canApproveBookSection' => false, 'canPublishBook' => false, 'planningBookPreview' => null, 'planningBookError' => null, 'evidence' => collect(),
            'canPreviewLegacy' => false, 'legacyUnits' => collect(),
            'assignableRoles' => [],
            'budgetPreview' => null,
            'accountMappings' => collect(), 'reconRuns' => collect(), 'monev' => null,
            'closingPolicies' => collect(), 'cycleApprovals' => collect(),
            'cycleClosings' => collect(), 'sharingDisputes' => collect(), 'disputePools' => collect(),
            'unitConsentPools' => collect(), 'signedPoolIds' => [], 'requiresUnitConsent' => false, 'myUnitId' => null,
            'impactAssessments' => collect(), 'reviewEscalations' => collect(),
            'myImpactAssessmentByPool' => [],
            'canControlClose' => false, 'canRaiseDispute' => false, 'cycleCurrent' => null,
            'materialityPolicies' => collect(), 'materialityExceptions' => collect(),
            'unmappedBudgetLines' => collect(),
            'units' => collect(), 'users' => collect(), 'cycles' => collect(), 'questions' => collect(),
            'instances' => collect(), 'invitations' => collect(), 'answers' => collect(), 'syntheses' => collect(),
            'books' => collect(), 'bookSections' => collect(), 'templates' => collect(),
            'budgets' => collect(), 'budgetSimulationChoices' => collect(), 'budgetDestinationChoices' => collect(),
            'budgetRevisions' => collect(), 'moreBudgetRevisions' => false, 'pools' => collect(),
            'poolRevisionHistory' => collect(), 'pendingPoolRevisions' => collect(), 'poolRevisionReview' => [], 'batches' => collect(), 'conflicts' => collect(),
            'myTasks' => [],
        ];
        if (!$this->organizationId) return $data;
        $orgId = $this->orgId();
        $data['org'] = Organization::findOrFail($orgId);
        $data['assignableRoles'] = array_diff_key(app(OrganizationRoleCatalog::class)->roles($orgId), ['owner' => true]);
        $data['canPreviewLegacy'] = auth()->user()->hasRole('superadmin');
        if ($data['canPreviewLegacy']) {
            $data['legacyUnits'] = \App\Models\Unit::query()->orderBy('nama')->get(['id','nama']);
        }
        $data['isManager'] = $this->access()->hasRole($orgId, (int)auth()->id(), ['owner','admin']);
        $data['isFinance'] = $this->access()->hasRole($orgId, (int)auth()->id(), ['owner','admin','finance']);
        $data['canControlClose'] = $this->access()->hasRole($orgId, (int)auth()->id(), ['owner','admin','finance','publisher']);
        $myWorkflowRoles = $this->access()->membership($orgId, (int)auth()->id())->roles ?? [];
        $data['canRaiseDispute'] = $this->access()->hasRole($orgId, (int)auth()->id(), ['owner','admin','finance','unit_manager','contributor']);
        $data['canEditBook'] = $this->access()->hasRole($orgId, (int)auth()->id(), ['owner','admin','editor']);
        $data['canApproveBookSection'] = $this->access()->hasRole($orgId, (int)auth()->id(), ['owner','admin','reviewer']);
        $data['canPublishBook'] = $this->access()->hasRole($orgId, (int)auth()->id(), ['owner','publisher']);
        $data['units'] = Unit::where('organization_id', $orgId)->orderBy('name')->get();
        $memberIds = Membership::where('organization_id', $orgId)->where('active', true)->pluck('user_id');
        $data['users'] = User::whereIn('id', $memberIds)->orderBy('name')->get(['id','name','email']);
        $data['cycles'] = Cycle::where('organization_id', $orgId)->orderByDesc('year')->get();
        $data['questions'] = Question::where('organization_id', $orgId)->where('active', true)->orderBy('code')->get();
        $data['templates'] = BookTemplate::where('organization_id', $orgId)->where('active',true)->orderBy('name')->get();
        $data['batches'] = $data['isFinance'] ? JournalBatch::where('organization_id', $orgId)->latest()->limit(12)->get() : collect();
        if ($this->cycleId) {
            $cycle = $this->cycle();
            $data['cycleCurrent'] = $cycle;
            if ($data['isFinance']) {
                // Use the same ordering and cap as the task inbox so older pending batches stay reachable.
                $pendingBatches = JournalBatch::awaitingSourceReview($cycle, (int)auth()->id())
                    ->oldest('id')->limit(12)->get();
                $data['batches'] = $pendingBatches->concat($data['batches'])->unique('id')->take(12)->values();
            }
            $planningHash = null;
            if ($this->bookId) {
                $book = $this->book();
                $data['bookSections'] = $book->sections()->get();
                if ($book->kind === 'planning' && $book->status === 'draft') {
                    try {
                        $data['planningBookPreview'] = app(\App\Services\RkaPlatform\PlanningBookReport::class)->capture($cycle);
                        $planningHash = $data['planningBookPreview']['planning_source_hash'];
                    } catch (ValidationException $e) {
                        $data['planningBookError'] = collect($e->errors())->flatten()->first();
                        $planningHash = '';
                    }
                }
            }
            $data['myTasks'] = app(\App\Services\RkaPlatform\TaskInboxService::class)
                ->forCycle($orgId, (int)$cycle->id, (int)auth()->id(),$planningHash);
            $consentSvc = app(\App\Services\RkaPlatform\SharedPoolUnitConsentService::class);
            $data['requiresUnitConsent'] = $consentSvc->isRequired($cycle);
            if (($cycle->settings['sharing_unit_approval_policy'] ?? '') === 'impact_based' &&
                $data['isFinance']) {
                $data['impactAssessments'] = DB::table('rka_shared_pool_impact_assessments')
                    ->where('organization_id',$orgId)->where('cycle_id',$cycle->id)
                    ->orderByDesc('id')->limit(30)->get();
                $data['reviewEscalations'] = DB::table('rka_shared_pool_escalations')
                    ->where('organization_id',$orgId)->where('cycle_id',$cycle->id)
                    ->orderByDesc('id')->limit(30)->get();
            }
            $membership = $this->access()->membership($orgId, (int)auth()->id());
            $data['myUnitId'] = $membership->unit_id;
            $data['canPrepareUnitBudget'] = !$data['isFinance'] && in_array('unit_manager', $membership->roles ?? [], true)
                && $membership->unit_id !== null && $data['units']->where('active', true)->contains('id', $membership->unit_id);
            $data['budgetCategories'] = [];
            $profile = \App\Services\RkaPlatform\BudgetSummaryService::profileFor($cycle);
            if (is_array($profile)) {
                $data['budgetCategories'] = array_merge($profile['income_categories'] ?? [], $profile['expense_categories'] ?? []);
            }
            if ($data['canPreviewLegacy'] && $data['isFinance'] && $cycle->status === 'draft') {
                $data['legacyCategories'] = \App\Models\RkaCategory::orderBy('sort_order')->orderBy('name')->get(['id','name','direction']);
            }
            if ($data['canPrepareUnitBudget']) {
                $unitBudgetQuery = BudgetLine::where('organization_id', $orgId)->where('cycle_id', $cycle->id)
                    ->where('unit_id', $membership->unit_id);
                $this->filterBudgetDraftList($unitBudgetQuery);
                $data['unitBudgets'] = $unitBudgetQuery->latest('id')->limit(30)->get();
            }

            if ($data['isFinance'] || ($data['requiresUnitConsent'] && in_array('unit_manager', $membership->roles ?? [], true))) {
                $data['pendingPoolRevisions'] = SharedPoolRevision::forCycle($cycle)->where('status', 'pending')->get()->keyBy('pool_id');
            }
            if ($data['isFinance']) {
                $data['poolRevisionHistory'] = SharedPoolRevision::forCycle($cycle)->latest('version')->get()->groupBy('pool_id');
            }
            if ($data['requiresUnitConsent'] && in_array('unit_manager', $membership->roles ?? [], true)
                && $membership->unit_id !== null) {
                $unitId = (int)$membership->unit_id;
                $data['unitConsentPools'] = SharedPool::where('organization_id', $orgId)
                    ->where('cycle_id', $cycle->id)->orderBy('id')->get()
                    ->filter(fn ($pool) => array_key_exists((string)$unitId, $pool->allocations ?? [])
                        && (float)($pool->allocations[$unitId] ?? 0) > 0)->values();
                foreach ($data['unitConsentPools'] as $pool) {
                    $assessment = app(SharingImpactGovernance::class)->forPool($pool);
                    $data['myImpactAssessmentByPool'][$pool->id] = $assessment;
                }
                $data['signedPoolIds'] = DB::table('rka_shared_pool_unit_consents')
                    ->where('organization_id', $orgId)->where('cycle_id', $cycle->id)
                    ->where('unit_id', $unitId)->get()->filter(function ($signature) use ($consentSvc, $data) {
                        $pool = $data['unitConsentPools']->firstWhere('id', $signature->pool_id);
                        return $pool && $signature->pool_version === $pool->version &&
                            $signature->allocation_hash === $consentSvc->allocationHash($pool);
                    })->pluck('pool_id')->all();
            }
            if ($data['isFinance']) {
                if ($this->monevOpen) {
                    $data['monev'] = app(\App\Services\RkaPlatform\BudgetMonitoringService::class)
                        ->view($cycle, (int) auth()->id());
                }
                $data['accountMappings'] = DB::table('rka_journal_account_mappings')
                    ->where('organization_id', $orgId)->where('cycle_id',$cycle->id)
                    ->orderByRaw('CASE WHEN active = ? AND created_by <> ? THEN 0 ELSE 1 END', [false, (int)auth()->id()])
                    ->orderByDesc('id')->limit(30)->get();
                $data['materialityPolicies'] = DB::table('rka_materiality_policies')
                    ->where('organization_id',$orgId)->where('cycle_id',$cycle->id)
                    ->orderByDesc('version')->limit(10)->get();
                $data['materialityExceptions'] = DB::table('rka_close_exceptions')
                    ->where('organization_id',$orgId)->where('cycle_id',$cycle->id)
                    ->orderByDesc('id')->limit(30)->get();
                $profile = \App\Services\RkaPlatform\BudgetSummaryService::profileFor($cycle) ?? [];
                $knownCategories = array_merge($profile['income_categories'] ?? [], $profile['expense_categories'] ?? []);
                $data['unmappedBudgetLines'] = BudgetLine::where('organization_id',$orgId)
                    ->where('cycle_id',$cycle->id)->where('status','approved')
                    ->whereNotIn('category', $knownCategories)->orderBy('id')->limit(50)->get();
                $data['reconRuns'] = DB::table('rka_reconciliation_runs')
                    ->where('organization_id', $orgId)->where('cycle_id',$cycle->id)
                    ->orderByDesc('version')->limit(8)->get()->map(function ($run) {
                        $run->report_data = json_decode($run->report, true) ?: [];
                        $run->report_data['excluded_budget_amount'] = app(SharedCostAllocator::class)
                            ->fromMinor((int)($run->report_data['excluded_budget_minor'] ?? 0));
                        return $run;
                    });
            }
            if ($data['isManager']) {
                $data['closingPolicies'] = ApprovalPolicy::where('organization_id', $orgId)
                    ->whereIn('action', ['cycle.close','cycle.reopen'])->latest()->limit(12)->get();
            }
            $eligibleApprovals = ApprovalRequest::where('organization_id', $orgId)
                ->where('subject_type', 'cycle')->where('subject_id', $cycle->id)
                ->where('status','pending')->get()->filter(function ($approval) use ($myWorkflowRoles) {
                    $required = $approval->steps_snapshot['steps'][$approval->current_step]['roles'] ?? [];
                    return $approval->requested_by !== (int)auth()->id() &&
                        count(array_intersect($required, $myWorkflowRoles)) > 0 &&
                        !$approval->decisions()->where('actor_id',auth()->id())->exists();
                });
            $data['canControlClose'] = $data['canControlClose'] || $eligibleApprovals->isNotEmpty();
            if ($data['canControlClose']) {
                $data['cycleApprovals'] = ApprovalRequest::where('organization_id', $orgId)
                    ->where('subject_type','cycle')->where('subject_id',$cycle->id)
                    ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', ['pending'])
                    ->orderByDesc('id')->limit(15)->get()->map(function ($approval) use ($myWorkflowRoles) {
                        $required = $approval->steps_snapshot['steps'][$approval->current_step]['roles'] ?? [];
                        $approval->can_decide = $approval->status === 'pending' &&
                            $approval->requested_by !== (int)auth()->id() &&
                            count(array_intersect($required, $myWorkflowRoles)) > 0 &&
                            !$approval->decisions()->where('actor_id', auth()->id())->exists();
                        return $approval;
                    });
                $data['cycleClosings'] = DB::table('rka_cycle_closings')
                    ->where('organization_id',$orgId)->where('cycle_id',$cycle->id)
                    ->orderByDesc('version')->limit(5)->get();
            }
            if ($data['canRaiseDispute']) {
                $data['disputePools'] = SharedPool::where('organization_id',$orgId)
                    ->where('cycle_id',$cycle->id)->orderBy('name')->get(['id','name']);
                $disputeQuery = DB::table('rka_sharing_disputes')
                    ->where('organization_id',$orgId)->where('cycle_id',$cycle->id);
                if (!$data['isFinance']) {
                    $ownUnit = $this->access()->membership($orgId, (int)auth()->id())->unit_id;
                    $disputeQuery->where('unit_id', $ownUnit ?: 0);
                }
                $data['sharingDisputes'] = $disputeQuery->orderByDesc('id')->limit(30)->get();
            }
            $data['instances'] = QuestionInstance::where('organization_id', $orgId)->where('cycle_id', $cycle->id)
                ->where(function ($query) use ($orgId) {
                    if ($this->access()->hasRole($orgId, (int)auth()->id(), ['owner','admin'])) return;
                    $query->where('owner_user_id', auth()->id())
                        ->orWhere('reviewer_user_id', auth()->id())
                        ->orWhereHas('invitations', fn ($q) => $q->where('invited_user_id', auth()->id())
                            ->whereIn('status', ['invited','accepted','completed'])->where('expires_at', '>', now()));
                })->orderByDesc('id')->get();
            $data['books'] = $this->access()->hasRole($orgId, (int)auth()->id(),
                ['owner','admin','editor','reviewer','publisher'])
                ? Book::where('organization_id', $orgId)->where('cycle_id', $cycle->id)->latest()->get()
                : collect();
            if ($data['isFinance']) {
                if ($this->reviewImportUnitId && $cycle->status === 'draft' &&
                    $data['units']->contains('id', $this->reviewImportUnitId)) {
                    $data['importReview'] = app(\App\Services\RkaPlatform\BudgetImportReview::class)
                        ->preview($cycle, (int) auth()->id(), $this->reviewImportUnitId);
                }
                if ($data['org']->currency === 'IDR' &&
                    preg_match('/^[1-9][0-9]{0,17}$/D', $this->budgetSimulationUnit) &&
                    $data['units']->contains('id', (int) $this->budgetSimulationUnit)) {
                    $transfer = $this->budgetSimulationDestination !== '';
                    $selected = static fn ($rows) => collect($rows)->pluck('id')->filter(
                        fn ($id) => is_string($id) && preg_match('/^[1-9][0-9]{0,17}$/D', $id)
                    )->take(2)->map(fn ($id) => (int) $id)->all();
                    $preview = app(\App\Services\RkaPlatform\BudgetChangePreview::class);
                    $data['budgetSimulationChoices'] = $preview->choices(
                        $cycle, (int) auth()->id(), (int) $this->budgetSimulationUnit, $this->budgetSimulationSearch,
                        $selected($transfer ? array_slice($this->budgetSimulationLines, 0, 1) : $this->budgetSimulationLines), $transfer,
                    );
                    if ($transfer && preg_match('/^[1-9][0-9]{0,17}$/D', $this->budgetSimulationDestination) &&
                        $data['units']->contains(fn ($unit) => (int) $unit->id === (int) $this->budgetSimulationDestination && $unit->active) &&
                        (int) $this->budgetSimulationUnit !== (int) $this->budgetSimulationDestination) {
                        $data['budgetDestinationChoices'] = $preview->choices(
                            $cycle, (int) auth()->id(), (int) $this->budgetSimulationDestination, $this->budgetSimulationSearch,
                            $selected(array_slice($this->budgetSimulationLines, 1, 1)), true,
                        );
                    }
                }
                $revisions = BudgetRevision::forCycle($cycle);
                $history = (clone $revisions)->where('status', '!=', 'pending')->latest('id')
                    ->limit($this->budgetRevisionHistoryLimit + 1)->get();
                $data['moreBudgetRevisions'] = $history->count() > $this->budgetRevisionHistoryLimit;
                $data['budgetRevisions'] = (clone $revisions)->where('status', 'pending')->latest('id')->get()
                    ->concat($history->take($this->budgetRevisionHistoryLimit));
                $scope = BudgetLine::where('organization_id', $orgId)->where('cycle_id', $cycle->id);
                $listQuery = clone $scope;
                $this->filterBudgetDraftList($listQuery);
                $data['budgets'] = $listQuery->orderByDesc('id')->limit(30)->get();
                $focusedBudget = $this->reviewBudgetId ? $scope->find($this->reviewBudgetId) : null;
                if ($focusedBudget) {
                    $data['budgets'] = $data['budgets']->reject(fn ($budget) => $budget->id === $focusedBudget->id)
                        ->prepend($focusedBudget);
                }
            }
            $data['pools'] = $data['isFinance'] ? SharedPool::where('organization_id', $orgId)
                ->where('cycle_id', $cycle->id)->orderByDesc('id')->get() : collect();
            foreach ($data['pools'] as $pool) {
                if (!$data['pendingPoolRevisions']->has($pool->id)) continue;
                $assessment = app(SharingImpactGovernance::class)->forPool($pool);
                $message = 'Siap ditinjau oleh pemeriksa independen.';
                $ready = false;
                try {
                    $consentSvc->requireAll($pool, $cycle);
                    $ready = !DB::table('rka_shared_pool_unit_consents')->where('pool_id', $pool->id)
                        ->where('pool_version', $pool->version)->where('approved_by', auth()->id())->exists();
                    if (!$ready) $message = 'Menunggu pemeriksa pusat yang bukan penanda tangan unit.';
                } catch (ValidationException $e) {
                    $message = collect($e->errors())->flatten()->first() ?? 'Persetujuan belum lengkap.';
                }
                $data['poolRevisionReview'][$pool->id] = [
                    'ready' => $ready, 'assessment' => $assessment, 'message' => $message,
                ];
            }
            $budgetProfile = \App\Services\RkaPlatform\BudgetSummaryService::profileFor($cycle) ?? null;
            if ($data['isFinance'] && is_array($budgetProfile)) {
                $data['budgetPreview'] = app(\App\Services\RkaPlatform\BudgetSummaryService::class)->preview($cycle, $budgetProfile);
            }
            $data['conflicts'] = $data['isManager'] ? NarrativeConflict::where('organization_id', $orgId)
                ->whereHas('instance', fn ($q) => $q->where('cycle_id', $cycle->id))
                ->where('status','open')->count() : 0;
        }
        if ($this->instanceId) {
            $instance = $this->instance();
            $data['selectedInstance'] = $instance;
            $data['invitations'] = $instance->invitations()->where(function ($q) {
                if ($this->access()->hasRole($this->orgId(), (int)auth()->id(), ['owner','admin']) ||
                    $this->instance()->owner_user_id === (int)auth()->id()) return;
                $q->where('invited_user_id', auth()->id());
            })->get();
            $data['isInstanceOwner'] = $instance->owner_user_id === (int)auth()->id();
            $data['canAnswer'] = $this->access()->canAnswerInstance($instance, (int)auth()->id());
            $data['canReview'] = $this->access()->canReviewInstance($instance, (int)auth()->id());
            $privileged = $this->access()->canViewAnswers($instance, (int)auth()->id());
            $answerQuery = $instance->answers();
            if (!$privileged) $answerQuery->where('author_id', auth()->id());
            $data['answers'] = $answerQuery->orderBy('author_id')->orderByDesc('revision')->get()
                ->unique('author_id')->values();
            $synthesisQuery = $instance->syntheses();
            if (!$privileged) $synthesisQuery->where('status', 'verified');
            $data['syntheses'] = $synthesisQuery->orderByDesc('version')->get();
            $evidenceQuery = EvidenceRecord::query()->where('organization_id', $orgId)
                ->where('instance_id', $instance->id);
            if (!$privileged) $evidenceQuery->where('uploaded_by', auth()->id());
            $data['evidence'] = $evidenceQuery->orderByDesc('id')->get();
        }
        return $data;
    }
}
