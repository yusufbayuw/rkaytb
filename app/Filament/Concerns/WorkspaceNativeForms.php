<?php

namespace App\Filament\Concerns;

use App\Models\RkaPlatform\{Membership,Unit,Question};
use App\Models\User;
use App\Services\RkaPlatform\OrganizationRoleCatalog;
use Filament\Forms\Components\{TextInput,Textarea,Select,DatePicker,ColorPicker,Checkbox};
use Filament\Schemas\Schema;

trait WorkspaceNativeForms
{
    private function nativeManager(): bool
    {
        return $this->organizationId && $this->access()->hasRole($this->orgId(),(int)auth()->id(),['owner','admin']);
    }

    private function nativeFinance(): bool
    {
        return $this->organizationId && $this->access()->hasRole($this->orgId(),(int)auth()->id(),['owner','admin','finance']);
    }

    private function nativeUnits(): array
    {
        return Unit::where('organization_id',$this->orgId())->orderBy('name')->pluck('name','id')->all();
    }

    private function nativeRoles(bool $owner=false): array
    {
        $roles=app(OrganizationRoleCatalog::class)->roles($this->orgId());
        return $owner?$roles:array_diff_key($roles,['owner'=>true]);
    }

    private function nativeUsers(): array
    {
        return User::whereIn('id',Membership::where('organization_id',$this->orgId())->where('active',true)->select('user_id'))
            ->orderBy('name')->pluck('name','id')->all();
    }

    public function table(\Filament\Tables\Table $table): \Filament\Tables\Table
    {
        return $table->query(fn()=>Unit::query()->when($this->nativeManager(),
            fn($q)=>$q->where('organization_id',$this->orgId()),fn($q)=>$q->whereRaw('1=0')))
            ->heading('Master unit Workspace')->description('Unit organisasi ini dipakai pada seluruh siklus anggaran.')
            ->columns([
                \Filament\Tables\Columns\TextColumn::make('name')->label('Unit')->searchable()->sortable(),
                \Filament\Tables\Columns\TextColumn::make('code')->label('Kode')->searchable()->sortable(),
                \Filament\Tables\Columns\IconColumn::make('active')->label('Aktif')->boolean(),
                \Filament\Tables\Columns\TextColumn::make('legacy_link')->label('Hubungan legacy')
                    ->state(fn(Unit $record)=>isset($record->attributes['legacy_unit_id'])?'terhubung ke unit lama':'—'),
            ])->defaultSort('name')->paginationPageOptions([10,25,50])->emptyStateHeading('Belum ada unit')
            ->striped();
    }

    // The established public properties are the form state; authorization and validation
    // continue to be enforced in the existing action methods, including direct requests.
    public function organizationForm(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('orgName')->label('Nama organisasi')->placeholder('Nama organisasi')->required()->maxLength(150),
        ])->hidden(fn()=>!auth()->user()?->hasAnyRole(['superadmin','admin-keuangan']));
    }

    public function brandingForm(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('orgBrand')->label('Nama tampilan')->required()->maxLength(150),
            ColorPicker::make('orgColor')->label('Warna utama (HEX)')->required(),
            TextInput::make('orgCurrency')->label('Mata uang (kode ISO)')->required()->maxLength(3),
            TextInput::make('orgLocale')->label('Locale')->required(),
            Select::make('orgTimezone')->label('Zona waktu IANA')->options(fn()=>array_combine(timezone_identifiers_list(),timezone_identifiers_list()))
                ->searchable()->preload()->required()->selectablePlaceholder(false),
        ])->columns(2)->hidden(fn()=>!$this->nativeManager());
    }

    public function unitForm(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('unitCode')->label('Kode unik unit')->placeholder('Kode unik unit')->required(),
            TextInput::make('unitName')->label('Nama unit')->placeholder('Nama unit')->required(),
        ])->hidden(fn()=>!$this->nativeManager());
    }

    public function membershipForm(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('memberEmail')->label('Email akun')->placeholder('Email akun yang sudah terdaftar')->email()->required(),
            Select::make('memberRole')->label('Role organisasi')->options(fn()=>$this->nativeRoles())->searchable()->preload()->required()->selectablePlaceholder(false)->live(),
            Select::make('memberUnitId')->label('Lingkup unit')->placeholder('Semua / tanpa unit')->options(fn()=>$this->nativeUnits())
                ->searchable()->preload()->required(fn()=>$this->memberRole==='unit_manager'),
        ])->hidden(fn()=>!$this->nativeManager());
    }

    public function cycleForm(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('cycleName')->label('Nama siklus')->placeholder('Nama siklus')->required(),
            TextInput::make('cycleYear')->label('Tahun anggaran')->placeholder('Tahun anggaran')->numeric()->required(),
            DatePicker::make('cycleStart')->label('Awal periode')->required()->native(false)->displayFormat('d/m/Y'),
            DatePicker::make('cycleEnd')->label('Akhir periode')->required()->native(false)->displayFormat('d/m/Y'),
        ])->hidden(fn()=>!$this->nativeManager());
    }

    public function workflowRoleForm(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('newWorkflowRoleCode')->label('Kode role')->placeholder('spv_keuangan')->required()->maxLength(50),
            TextInput::make('newWorkflowRoleLabel')->label('Nama jabatan')->placeholder('Supervisor Keuangan')->required()->maxLength(100),
        ])->columns(2)->hidden(fn()=>!$this->nativeManager());
    }

    public function legacyMasterForm(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('legacyMasterUnitId')->label('Unit sumber master')->options(fn()=>\App\Models\Unit::orderBy('nama')->pluck('nama','id')->all())
                ->searchable()->preload()->required(),
            Select::make('legacyMasterTargetUnitId')->label('Unit tujuan master')->placeholder('Buat jika belum ada / pakai hubungan existing')
                ->options(fn()=>Unit::where('organization_id',$this->orgId())->where('active',true)->orderBy('name')->pluck('name','id')->all())->searchable()->preload(),
        ])->columns(2)->hidden(fn()=>!$this->nativeManager()||!auth()->user()?->hasRole('superadmin'));
    }

    public function questionForm(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('questionCode')->label('Kode pertanyaan')->placeholder('Kode pertanyaan')->required(),
            Textarea::make('questionText')->label('Pertanyaan')->placeholder('Pertanyaan')->rows(3)->required(),
            TextInput::make('questionDomain')->label('Domain substansi')->placeholder('Domain substansi')->required(),
            Select::make('questionOwnerRole')->label('Penanggung jawab substansi')->options(fn()=>$this->nativeRoles(true))->searchable()->preload()->required()->selectablePlaceholder(false),
            Checkbox::make('questionEvidenceRequired')->label('Jawaban wajib disertai bukti yang diverifikasi'),
        ])->hidden(fn()=>!$this->nativeManager());
    }

    public function assignmentForm(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('newQuestionId')->label('Pertanyaan')->options(fn()=>Question::where('organization_id',$this->orgId())->where('active',true)->orderBy('code')->get()->mapWithKeys(fn($q)=>[$q->id=>$q->code.' — '.\Illuminate\Support\Str::limit($q->prompt,65)])->all())->searchable()->preload()->required(),
            Select::make('newOwnerUserId')->label('Penanggung jawab')->options(fn()=>$this->nativeUsers())->searchable()->preload()->required(),
            Select::make('newUnitId')->label('Unit pemilik (opsional)')->placeholder('Tidak terikat unit')->options(fn()=>$this->nativeUnits())->searchable()->preload(),
            Select::make('newReviewerUserId')->label('Reviewer independen')->options(fn()=>$this->nativeUsers())->searchable()->preload(),
        ])->hidden(fn()=>!$this->nativeManager());
    }

    public function budgetProfileForm(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('budgetIncomeCategories')->label('Kategori pendapatan')->placeholder('Contoh: TUITION, GRANT'),
            TextInput::make('budgetExpenseCategories')->label('Kategori belanja (biaya dan investasi)')->placeholder('Contoh: SALARY, OPERATIONS'),
            TextInput::make('budgetExcludedIncomeCategories')->label('Pendapatan yang dikecualikan (opsional)')->placeholder('Harus termasuk kategori pendapatan'),
            Checkbox::make('budgetSharingAlreadyInExpense')->label('Biaya bersama sudah tercakup dalam kategori biaya'),
            Select::make('budgetInvestmentMode')->label('Klasifikasi investasi')->options([
                'unclassified'=>'Belum dipisahkan (kompatibilitas)','none'=>'Tidak ada kategori investasi','split'=>'Pisahkan investasi dari biaya',
            ])->selectablePlaceholder(false)->live()->required(),
            TextInput::make('budgetInvestmentCategories')->label('Kode kategori investasi')->placeholder('Contoh: INVESTMENT')
                ->helperText('Harus termasuk kategori belanja. Hanya ditetapkan sebelum anggaran disetujui.')->visible(fn()=>$this->budgetInvestmentMode==='split'),
        ])->columns(2)->hidden(fn()=>!$this->nativeFinance());
    }
}
