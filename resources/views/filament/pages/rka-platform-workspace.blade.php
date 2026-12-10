<x-filament-panels::page>
    <div class="space-y-6">
        <div class="rounded-xl bg-white dark:bg-gray-800 shadow p-5">
            <h2 class="text-xl font-semibold">Workspace RKA</h2>
            <p class="text-sm text-gray-500">Perencanaan dan Buku RKA lintas organisasi. Nama, unit, jabatan, pertanyaan dan template dikelola oleh pengguna, tanpa organisasi contoh.</p>
            @if($canUseBudgetTable ?? false)
                <div class="mt-3"><x-filament::button tag="a" href="{{ \App\Filament\Pages\RkaBudget::getUrl(['organization'=>$organizationId,'cycle'=>$cycleId]) }}" icon="heroicon-o-table-cells">Buka tabel Anggaran RKA</x-filament::button></div>
            @endif
            @if($organizations->count())
                <div class="flex flex-wrap gap-2 mt-4">
                    @foreach($organizations as $organization)
                        <button type="button" wire:click="selectOrganization({{ $organization->id }})"
                            class="px-3 py-2 rounded-lg border {{ $organizationId === $organization->id ? 'bg-primary-50 border-primary-500' : 'dark:border-gray-600' }}">
                            {{ $organization->brand_name ?: $organization->name }}
                        </button>
                    @endforeach
                </div>
            @endif
            @if($canBootstrap)
                <form wire:submit.prevent="createOrganization" class="mt-4 flex flex-wrap gap-2 items-end">
                    <div><label class="block text-sm font-medium mb-1">Buat organisasi baru</label>
                        <input wire:model="orgName" class="border rounded-lg p-2 dark:bg-gray-900" placeholder="Nama organisasi" /></div>
                    <button type="submit" class="px-4 py-2 rounded-lg bg-primary-600 text-white">Buat</button>
                </form>
            @endif
        </div>
        @if(!$org)
            <div class="rounded-xl bg-white dark:bg-gray-800 shadow p-5">Belum ada organisasi yang dapat diakses. Hubungi administrator untuk mendapatkan penugasan, atau buat organisasi jika Anda berwenang.</div>
        @else
            <div class="rounded-xl bg-white dark:bg-gray-800 shadow p-5 space-y-2">
                <div class="flex flex-wrap justify-between items-center gap-2">
                    <div>
                        <h2 class="text-lg font-semibold">{{ $org->brand_name ?: $org->name }}</h2>
                        <p class="text-sm text-gray-500">RKA white-label · {{ $org->currency }} · {{ $org->timezone }}</p>
                    </div>
                    <div id="rka-cycle-context" data-cycle-id="{{ $cycleId }}" class="text-sm">Siklus aktif:
                        @if($cycles->count())
                            <select aria-label="Siklus RKA" class="border rounded-lg p-2 dark:bg-gray-900" wire:change="selectCycle($event.target.value)">
                                @foreach($cycles as $cycle)
                                    <option value="{{ $cycle->id }}" @selected($cycleId === $cycle->id)>{{ $cycle->name }} — {{ $cycle->year }}</option>
                                @endforeach
                            </select>
                        @else
                            Belum ada siklus
                        @endif
                    </div>
                </div>
            </div>

            @include('filament.pages.partials.rka-workspace-navigation')

            @if($cycleId && $isFinance)
                <div class="rounded-xl bg-white dark:bg-gray-800 shadow p-5 space-y-2" id="rka-monev-panel" tabindex="-1" wire:loading.attr="inert" wire:target="selectCycle,selectOrganization">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h3 class="font-semibold">Monev Anggaran</h3>
                            <p class="text-xs text-gray-500">Bandingkan pagu dan realisasi siklus aktif.</p>
                        </div>
                        <x-filament::button type="button" color="gray" wire:click="toggleMonev" wire:loading.attr="disabled" wire:target="toggleMonev" aria-expanded="{{ $monevOpen ? 'true' : 'false' }}">
                            {{ $monevOpen ? 'Tutup Monev' : 'Lihat Monev anggaran' }}
                        </x-filament::button>
                    </div>
                    <span wire:loading wire:target="toggleMonev" class="text-xs text-gray-500">Memuat realisasi...</span>
                    @if($monev)
                        @include('filament.pages.partials.rka-monev', ['monitoring' => $monev])
                    @endif
                </div>
            @endif

            @if($cycleId)
                <div class="rounded-xl bg-white dark:bg-gray-800 shadow p-5 space-y-3" id="rka-my-tasks" tabindex="-1" wire:loading.attr="inert" wire:target="selectCycle,selectOrganization">
                    <div class="flex items-center justify-between gap-3">
                        <h3 class="text-lg font-semibold">Tugas Saya <span class="text-sm font-normal text-gray-500">({{ count($myTasks) }})</span></h3>
                        <span class="text-xs text-gray-500">Diperbarui otomatis dari status pekerjaan</span>
                    </div>
                    @forelse($myTasks as $task)
                        <div wire:key="task-{{ $cycleId }}-{{ $task['key'] }}" class="flex flex-wrap items-center justify-between gap-3 border dark:border-gray-600 rounded-lg p-3 text-sm">
                            <div class="min-w-0 flex-1">
                                <div class="font-medium">{{ $task['title'] }}</div>
                                <p class="text-xs text-gray-500 mt-1">{{ \Illuminate\Support\Str::limit($task['detail'], 160) }}</p>
                                @if($task['action'] === 'review_budget')
                                    <p class="text-xs text-gray-700 dark:text-gray-200 mt-1">Unit: {{ $task['unit'] }} · Kategori: {{ $task['category'] }}</p>
                                @endif
                                @if($task['due'])
                                    @php $overdue = \Illuminate\Support\Carbon::parse($task['due'])->isPast(); @endphp
                                    <p class="text-xs {{ $overdue ? 'text-red-700 font-semibold' : 'text-amber-700' }} mt-1">
                                        {{ $overdue ? 'Lewat tenggat:' : 'Tenggat:' }} {{ $task['due'] }}
                                    </p>
                                @endif
                            </div>
                            @if($task['action'] === 'open_question')
                                <button type="button" wire:click="selectInstance({{ $task['id'] }})" class="border rounded-lg px-3 py-2">Buka tugas</button>
                            @elseif($task['action'] === 'review_budget')
                                <button type="button" wire:click="focusBudgetReview({{ $task['id'] }})" class="min-h-11 rounded-lg border px-3 py-2 font-medium">Tinjau anggaran</button>
                            @elseif($task['action'] === 'review_budget_import')
                                <x-filament::button type="button" color="gray" wire:click="focusBudgetImportReview({{ $task['id'] }})">Tinjau impor</x-filament::button>
                            @elseif($task['action'] === 'review_budget_revision')
                                <x-filament::button type="button" color="gray" wire:click="focusBudgetRevision({{ $task['id'] }})">Tinjau revisi</x-filament::button>
                            @elseif($task['action'] === 'review_sharing_pool')
                                <x-filament::button type="button" color="gray" wire:click="focusSharingPool({{ $task['id'] }})">Tinjau alokasi</x-filament::button>
                            @elseif($task['action'] === 'book_section')
                                <x-filament::button type="button" color="gray" wire:click="focusBookSection({{ $task['id'] }})">Buka bagian buku</x-filament::button>
                            @elseif($task['action'] === 'book_publish')
                                <x-filament::button type="button" color="gray" wire:click="focusBookPublication({{ $task['id'] }})">Buka penerbitan</x-filament::button>
                            @elseif($task['action'] === 'accept_invite')
                                <button type="button" wire:click="acceptInvite({{ $task['id'] }})" class="border rounded-lg px-3 py-2">Terima undangan</button>
                            @elseif(in_array($task['action'], ['review_journal_batch', 'review_mapping', 'review_reconciliation', 'approval'], true))
                                @php
                                    $target = 'rka-'.$task['action'].'-'.$task['id'];
                                    $label = match($task['action']) {
                                        'review_journal_batch' => 'Tinjau sumber jurnal',
                                        'review_mapping' => 'Tinjau mapping',
                                        'review_reconciliation' => 'Tinjau rekonsiliasi',
                                        'approval' => 'Buka keputusan',
                                    };
                                @endphp
                                <a href="#{{ $target }}" x-data
                                   x-on:click.prevent="
                                       const target = document.getElementById($el.hash.slice(1));
                                       if (target) {
                                           const section = target.closest('details');
                                           if (section) section.open = true;
                                           $nextTick(() => { target.focus({ preventScroll: true }); target.scrollIntoView({ block: 'center' }); });
                                       }
                                   "
                                   class="border rounded-lg px-3 py-2 text-primary-600">{{ $label }}</a>
                            @endif
                        </div>
                    @empty
                        <p class="text-sm text-gray-500">Tidak ada tugas yang masuk ke daftar Anda. Tindakan lain yang tersedia tetap ada di bagian terkait.</p>
                    @endforelse
                    <p class="text-xs text-gray-500">Tugas ditampilkan sesuai peran dan unit. Persetujuan tetap dilakukan oleh pemeriksa independen.</p>
                </div>
            @endif

            @if($isManager)
                <details wire:ignore.self class="rounded-xl bg-white dark:bg-gray-800 shadow p-5">
                    <summary class="font-semibold cursor-pointer">Identitas Organisasi / White Label</summary>
                    <form wire:submit.prevent="updateBranding" class="grid md:grid-cols-2 gap-3 mt-4">
                        <div><label class="block text-xs mb-1">Nama tampilan</label><input wire:model="orgBrand" class="w-full border rounded-lg p-2 dark:bg-gray-900" /></div>
                        <div><label class="block text-xs mb-1">Warna utama (HEX)</label><input wire:model="orgColor" class="w-full border rounded-lg p-2 dark:bg-gray-900" /></div>
                        <div><label class="block text-xs mb-1">Mata uang (kode ISO)</label><input wire:model="orgCurrency" class="w-full border rounded-lg p-2 dark:bg-gray-900" /></div>
                        <div><label class="block text-xs mb-1">Locale</label><input wire:model="orgLocale" class="w-full border rounded-lg p-2 dark:bg-gray-900" /></div>
                        <div><label class="block text-xs mb-1">Zona waktu IANA</label><input wire:model="orgTimezone" class="w-full border rounded-lg p-2 dark:bg-gray-900" /></div>
                        <div class="flex items-end"><button type="submit" class="px-4 py-2 rounded-lg bg-primary-600 text-white">Simpan Pengaturan</button></div>
                    </form>
                    <p class="text-xs text-gray-500 mt-3">Logo dokumen dan pengaturan tipografi lanjutan belum tersedia pada tahap ini.</p>
                </details>
                <details wire:ignore.self class="rounded-xl bg-white dark:bg-gray-800 shadow p-5" id="rka-master" tabindex="-1">
                    <summary class="font-semibold cursor-pointer">Pengaturan Organisasi, Unit dan Pengguna</summary>
                    <p class="text-xs text-gray-500 mt-2">Unit dan keanggotaan Workspace adalah master untuk seluruh tahun anggaran baru. Tidak perlu membuat ulang unit pada menu Data Lama.</p>
                    <div class="grid lg:grid-cols-3 gap-5 mt-4">
                        <form wire:submit.prevent="createUnit" class="space-y-2">
                            <h3 class="font-medium">Unit</h3>
                            <input wire:model="unitCode" placeholder="Kode unik unit" class="w-full border rounded-lg p-2 dark:bg-gray-900" />
                            <input wire:model="unitName" placeholder="Nama unit" class="w-full border rounded-lg p-2 dark:bg-gray-900" />
                            <button class="px-4 py-2 bg-primary-600 text-white rounded-lg">Tambah Unit</button>
                        </form>
                        <form wire:submit.prevent="addMember" class="space-y-2">
                            <h3 class="font-medium">Keanggotaan</h3>
                            <input wire:model="memberEmail" type="email" placeholder="Email akun yang sudah terdaftar" class="w-full border rounded-lg p-2 dark:bg-gray-900" />
                            <select wire:model="memberRole" class="w-full border rounded-lg p-2 dark:bg-gray-900">
                                @foreach($assignableRoles as $code => $label)
                                    <option value="{{ $code }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            <label class="block text-xs">Lingkup unit (wajib untuk penanggung jawab unit)</label>
                            <select wire:model="memberUnitId" class="w-full border rounded-lg p-2 dark:bg-gray-900">
                                <option value="">Semua / tanpa unit</option>
                                @foreach($units as $unit)<option value="{{ $unit->id }}">{{ $unit->name }}</option>@endforeach
                            </select>
                            <button class="px-4 py-2 bg-primary-600 text-white rounded-lg">Tambahkan Anggota</button>
                        </form>
                        <form wire:submit.prevent="createCycle" class="space-y-2">
                            <h3 class="font-medium">Siklus Anggaran</h3>
                            <input wire:model="cycleName" placeholder="Nama siklus" class="w-full border rounded-lg p-2 dark:bg-gray-900" />
                            <input wire:model="cycleYear" type="number" placeholder="Tahun anggaran" class="w-full border rounded-lg p-2 dark:bg-gray-900" />
                            <label class="text-sm">Awal periode</label>
                            <input wire:model="cycleStart" type="date" class="w-full border rounded-lg p-2 dark:bg-gray-900" />
                            <label class="text-sm">Akhir periode</label>
                            <input wire:model="cycleEnd" type="date" class="w-full border rounded-lg p-2 dark:bg-gray-900" />
                            <button class="px-4 py-2 bg-primary-600 text-white rounded-lg">Buat Siklus</button>
                        </form>
                    </div>
                    @if($canPreviewLegacy && $legacyUnits->isNotEmpty())
                        <details wire:ignore.self class="mt-4 border dark:border-gray-700 rounded-lg p-3">
                            <summary class="cursor-pointer text-sm font-medium">Gunakan unit RKA lama</summary>
                            <p class="text-xs text-gray-500 mt-2">Pilih sumber yang benar untuk organisasi ini. Hubungkan ke unit Workspace existing, atau buat satu kali dari nama lama. Setelah terhubung, pemetaan anggaran memakai unit yang sama.</p>
                            <form wire:submit.prevent="adoptLegacyUnit" class="mt-3 grid sm:grid-cols-2 gap-2">
                                <label class="text-sm">Unit sumber
                                    <select aria-label="Unit sumber master" wire:model="legacyMasterUnitId" class="block w-full rounded-lg border p-2 dark:bg-gray-900">
                                        <option value="">Pilih unit lama</option>
                                        @foreach($legacyUnits as $unit)<option value="{{ $unit->id }}">{{ $unit->nama }}</option>@endforeach
                                    </select>
                                </label>
                                <label class="text-sm">Unit Workspace
                                    <select aria-label="Unit tujuan master" wire:model="legacyMasterTargetUnitId" class="block w-full rounded-lg border p-2 dark:bg-gray-900">
                                        <option value="">Buat jika belum ada / pakai hubungan existing</option>
                                        @foreach($units->where('active',true) as $unit)<option value="{{ $unit->id }}">{{ $unit->name }} ({{ $unit->code }})</option>@endforeach
                                    </select>
                                </label>
                                <div class="sm:col-span-2">
                                    <x-filament::button type="submit" wire:confirm="Konfirmasi unit lama ini milik organisasi yang dipilih dan gunakan unit Workspace tujuan.">Gunakan unit lama</x-filament::button>
                                    @foreach(['legacyMasterUnitId','legacyMasterTargetUnitId'] as $field) @error($field)<p role="alert" class="text-sm text-danger-600">{{ $message }}</p>@enderror @endforeach
                                </div>
                            </form>
                        </details>
                    @endif
                    <div class="mt-4 rounded-lg border dark:border-gray-700 p-3">
                        <h3 class="font-medium text-sm">Master unit Workspace</h3>
                        <div class="max-h-48 overflow-y-auto text-sm mt-2">
                            @forelse($units as $unit)
                                <div class="flex items-center justify-between border-b dark:border-gray-700 py-2 gap-2">
                                    <span>{{ $unit->name }} ({{ $unit->code }})</span>
                                    <span class="text-xs text-gray-500">{{ $unit->active?'Aktif':'Nonaktif' }}{{ isset($unit->attributes['legacy_unit_id'])?' · terhubung ke unit lama':'' }}</span>
                                </div>
                            @empty<p class="text-gray-500">Belum ada unit.</p>@endforelse
                        </div>
                    </div>
                    <details wire:ignore.self class="mt-4 border dark:border-gray-700 rounded-lg p-3">
                        <summary class="cursor-pointer text-sm font-medium">Role dan Jabatan Persetujuan Kustom</summary>
                        <p class="text-xs text-gray-500 mt-2">Peran organisasi mengatur pekerjaan dan approval di organisasi ini, terpisah dari Settings → Role (akses global). Tambahkan anggota menggunakan email akun yang sudah ada. Role baru tidak otomatis mendapatkan akses admin atau keuangan.</p>
                        <form wire:submit.prevent="addWorkflowRole" class="flex flex-wrap gap-3 mt-3">
                            <div><label class="block text-xs mb-1">Kode role</label>
                                <input wire:model="newWorkflowRoleCode" class="border rounded-lg p-2 dark:bg-gray-900" placeholder="spv_keuangan" /></div>
                            <div><label class="block text-xs mb-1">Nama jabatan</label>
                                <input wire:model="newWorkflowRoleLabel" class="border rounded-lg p-2 dark:bg-gray-900" placeholder="Supervisor Keuangan" /></div>
                            <button type="submit" class="px-4 py-2 bg-primary-600 text-white rounded-lg">Tambah Role</button>
                        </form>
                        <div class="flex flex-wrap gap-2 mt-3 text-xs">
                            @foreach(['owner' => \App\Services\RkaPlatform\OrganizationRoleCatalog::BASE['owner']] + $assignableRoles as $code => $label)
                                <span class="border rounded px-2 py-1">{{ $label }} ({{ $code }})</span>
                            @endforeach
                        </div>
                    </details>
                    <p class="mt-4 text-xs text-gray-500">Unit aktif: {{ $units->count() }} · Anggota aktif: {{ $users->count() }} · Siklus: {{ $cycles->count() }}</p>
                </details>
            @endif

            @if($canPreviewLegacy)
                <details wire:ignore.self class="rounded-xl bg-white dark:bg-gray-800 shadow p-5" id="rka-legacy" tabindex="-1">
                    <summary class="font-semibold cursor-pointer">Audit Referensi RKA Existing (Baca Saja)</summary>
                    <p class="text-xs text-gray-500 mt-2">Bagian arsip ini hanya membaca tabel historis. Untuk memindahkan anggaran aktif, gunakan pemetaan di bawah jika tersedia.</p>
                    <form wire:submit.prevent="previewLegacy" class="flex gap-3 flex-wrap items-end mt-4">
                        <div><label class="block text-xs mb-1">Jenis sumber</label>
                            <select wire:model="legacySource" class="border rounded-lg p-2 dark:bg-gray-900">
                                @foreach(\App\Services\RkaPlatform\LegacyBudgetPreviewService::SOURCES as $key => $table)
                                    <option value="{{ $key }}">{{ $key }} ({{ $table }})</option>
                                @endforeach
                            </select></div>
                        <div><label class="block text-xs mb-1">Unit RKA existing</label>
                            <select wire:model="legacyUnitId" class="border rounded-lg p-2 dark:bg-gray-900">
                                <option value="">Pilih unit lama</option>
                                @foreach($legacyUnits as $unit)
                                    <option value="{{ $unit->id }}">{{ $unit->nama }}</option>
                                @endforeach
                            </select></div>
                        <button type="submit" class="px-4 py-2 bg-primary-600 text-white rounded-lg">Pratinjau</button>
                    </form>
                    @if($legacyPreview)
                        <div class="mt-4 space-y-2">
                            <p class="text-sm">{{ $legacyPreview['unit'] }} · {{ $legacyPreview['source'] }} · {{ $legacyPreview['count'] }} baris</p>
                            <p class="text-xs text-amber-700">{{ $legacyPreview['warning'] }}</p>
                            <div class="overflow-x-auto"><table class="w-full text-sm">
                                <thead><tr class="text-left"><th class="p-2">ID lama</th><th class="p-2">Akun</th><th class="p-2">Uraian</th><th class="p-2">Total tersimpan (teks)</th></tr></thead>
                                <tbody>
                                    @foreach($legacyPreview['sample'] as $item)
                                        <tr class="border-t dark:border-gray-700">
                                            <td class="p-2">{{ $item['id'] }}</td><td class="p-2">{{ $item['account'] }}</td>
                                            <td class="p-2">{{ $item['description'] }}</td><td class="p-2">{{ $item['total_as_stored'] }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table></div>
                        </div>
                    @endif
                    @if($isFinance)
                        @include('filament.pages.partials.rka-transition')
                    @endif
                    @if(isset($legacyCategories))
                        @include('filament.pages.partials.rka-legacy-transfer')
                    @endif
                </details>
            @endif

            @if($cycleId)
                @if($isManager)
                    <details wire:ignore.self class="rounded-xl bg-white dark:bg-gray-800 shadow p-5">
                        <summary class="font-semibold cursor-pointer">Bank Pertanyaan dan Penugasan</summary>
                        <div class="mt-4 flex flex-wrap items-center gap-3 rounded-lg border dark:border-gray-600 p-3">
                            <div class="flex-1">
                                <p class="text-sm font-medium">Penugasan otomatis</p>
                                <p class="text-xs text-gray-500 mt-1">Gunakan peran dan unit yang sudah diatur. Hanya tugas dengan satu pemilik jelas dan reviewer independen yang dibuat; penugasan existing tidak diubah.</p>
                            </div>
                            <button type="button" wire:click="assignQuestionsAutomatically" class="px-4 py-2 bg-primary-600 text-white rounded-lg">Siapkan Penugasan</button>
                        </div>
                        <div class="grid lg:grid-cols-2 gap-5 mt-4">
                            <form wire:submit.prevent="createQuestion" class="space-y-2">
                                <h3 class="font-medium">Buat Pertanyaan</h3>
                                <input wire:model="questionCode" placeholder="Kode pertanyaan" class="w-full border rounded-lg p-2 dark:bg-gray-900" />
                                <textarea wire:model="questionText" rows="3" placeholder="Pertanyaan" class="w-full border rounded-lg p-2 dark:bg-gray-900"></textarea>
                                <input wire:model="questionDomain" placeholder="Domain substansi" class="w-full border rounded-lg p-2 dark:bg-gray-900" />
                                <label class="block text-xs">Penanggung jawab substansi</label>
                                <select wire:model="questionOwnerRole" class="w-full border rounded-lg p-2 dark:bg-gray-900">
                                    <option value="owner">Pemilik Organisasi</option>
                                    @foreach($assignableRoles as $code => $label)
                                        <option value="{{ $code }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                                <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="questionEvidenceRequired" /> Jawaban wajib disertai bukti yang diverifikasi</label>
                                <details wire:ignore.self class="border dark:border-gray-600 rounded-lg p-3">
                                    <summary class="cursor-pointer text-xs">Aturan lanjutan (opsional)</summary>
                                    <label class="flex gap-2 mt-3 text-sm"><input type="checkbox" wire:model.live="questionAdvanced" /> Aktifkan aturan berbasis JSON</label>
                                    @if($questionAdvanced)
                                        <label class="block text-xs mt-3">Aturan relevansi pertanyaan</label>
                                        <textarea wire:model="questionRulesJson" rows="3" class="w-full border rounded-lg p-2 font-mono text-xs dark:bg-gray-900"></textarea>
                                        <label class="block text-xs mt-3">Kebijakan bukti</label>
                                        <textarea wire:model="questionEvidenceJson" rows="3" class="w-full border rounded-lg p-2 font-mono text-xs dark:bg-gray-900"></textarea>
                                    @endif
                                </details>
                                <button class="px-4 py-2 bg-primary-600 text-white rounded-lg">Simpan Pertanyaan</button>
                            </form>
                            <form wire:submit.prevent="createInstance" class="space-y-2">
                                <h3 class="font-medium">Tugaskan Pertanyaan</h3>
                                <select wire:model="newQuestionId" class="w-full border rounded-lg p-2 dark:bg-gray-900">
                                    <option value="">Pilih pertanyaan</option>
                                    @foreach($questions as $question)
                                        <option value="{{ $question->id }}">{{ $question->code }} — {{ \Illuminate\Support\Str::limit($question->prompt, 65) }}</option>
                                    @endforeach
                                </select>
                                <select wire:model="newOwnerUserId" class="w-full border rounded-lg p-2 dark:bg-gray-900">
                                    <option value="">Pilih penanggung jawab</option>
                                    @foreach($users as $user)
                                        <option value="{{ $user->id }}">{{ $user->name }}</option>
                                    @endforeach
                                </select>
                                <label class="text-xs">Unit pemilik (opsional)</label>
                                <select wire:model="newUnitId" class="w-full border rounded-lg p-2 dark:bg-gray-900">
                                    <option value="">Tidak terikat unit</option>
                                    @foreach($units as $unit)<option value="{{ $unit->id }}">{{ $unit->name }}</option>@endforeach
                                </select>
                                <label class="text-xs">Reviewer independen</label>
                                <select wire:model="newReviewerUserId" class="w-full border rounded-lg p-2 dark:bg-gray-900">
                                    <option value="">Pilih reviewer</option>
                                    @foreach($users as $user)<option value="{{ $user->id }}">{{ $user->name }}</option>@endforeach
                                </select>
                                <details wire:ignore.self class="border dark:border-gray-600 rounded-lg p-3">
                                    <summary class="cursor-pointer text-xs">Konteks aturan lanjutan (opsional)</summary>
                                    <textarea wire:model="questionContextJson" rows="3" class="w-full border rounded-lg p-2 mt-3 font-mono text-xs dark:bg-gray-900"></textarea>
                                </details>
                                <button class="px-4 py-2 bg-primary-600 text-white rounded-lg">Buat Penugasan</button>
                            </form>
                        </div>
                    </details>
                @endif

                <div id="rka-narrative" tabindex="-1" class="grid lg:grid-cols-3 gap-5">
                    <div class="rounded-xl bg-white dark:bg-gray-800 shadow p-5">
                        <h3 class="font-semibold">Pertanyaan Saya dan Unit</h3>
                        <div class="mt-3 space-y-2 max-h-96 overflow-auto">
                            @forelse($instances as $instance)
                                <button type="button" wire:click="selectInstance({{ $instance->id }})"
                                    class="text-left block w-full border rounded-lg p-3 {{ $instanceId === $instance->id ? 'border-primary-500' : 'dark:border-gray-600' }}">
                                    <span class="block text-sm">{{ \Illuminate\Support\Str::limit($instance->prompt_snapshot, 95) }}</span>
                                    <span class="block text-xs text-gray-500 mt-1">{{ $instance->status }} · #{{ $instance->id }}</span>
                                </button>
                            @empty
                                <p class="text-sm text-gray-500 mt-3">Belum ada penugasan.</p>
                            @endforelse
                        </div>
                    </div>
                    <div id="rka-question-work" tabindex="-1" x-data x-on:rka-question-focused.window="
                        $nextTick(() => { $el.focus({ preventScroll: true }); $el.scrollIntoView({ block: 'start' }); });
                    " class="min-w-0 lg:col-span-2 rounded-xl bg-white dark:bg-gray-800 shadow p-5">
                        @if($instanceId)
                            <h3 class="font-semibold">Jawaban dan Sintesis</h3>
                            <p class="mt-3 font-medium whitespace-pre-wrap break-words" aria-label="Pertanyaan terpilih">{{ $selectedInstance->prompt_snapshot }}</p>
                            <p class="text-xs text-gray-500 mt-1">{{ $selectedInstance->status === 'verified' ? 'Terverifikasi' : ($selectedInstance->status === 'open' ? 'Terbuka' : 'Ditutup') }} · #{{ $selectedInstance->id }}</p>
                            @foreach(['answer','answerText','synthesis','synthesisText','synthesisAnswerIds','invitation','answerEvidenceFile'] as $field)
                                @error($field)<p role="alert" class="mt-2 text-sm text-danger-600">{{ $message }}</p>@enderror
                            @endforeach
                            <p class="text-xs text-gray-500 mt-1">Jawaban tiap kontributor disimpan sebagai versi tersendiri.</p>
                            @if($canAnswer)
                            <form wire:submit.prevent="submitAnswer" class="space-y-2 mt-4">
                                <label class="text-sm font-medium">Jawaban saya (revisi {{ $answerRevision }})</label>
                                <textarea wire:model="answerText" rows="4" class="w-full border rounded-lg p-2 dark:bg-gray-900" placeholder="Berikan jawaban berdasarkan fakta dan sumber."></textarea>
                                <button class="px-4 py-2 bg-primary-600 text-white rounded-lg">Kirim Jawaban</button>
                            </form>
                            @if($answerRevision > 0)
                                <form wire:submit.prevent="uploadAnswerEvidence" class="flex flex-wrap gap-2 items-end mt-3">
                                    <div><label class="block text-xs mb-1">Bukti pendukung (privat)</label>
                                        <input wire:model="answerEvidenceFile" type="file" accept=".pdf,.docx,.xlsx,.jpg,.jpeg,.png" /></div>
                                    <button type="submit" class="px-3 py-2 rounded-lg border" wire:loading.attr="disabled">Unggah Bukti</button>
                                </form>
                            @endif
                            @endif
                            <div class="space-y-2 mt-5">
                                <h4 class="font-medium text-sm">Jawaban terkumpul</h4>
                                @forelse($answers as $answer)
                                    <label class="block border dark:border-gray-600 rounded-lg p-3 text-sm">
                                        @if(($isManager || $isInstanceOwner) && $selectedInstance->status === 'open')
                                            <input type="checkbox" value="{{ $answer->id }}" wire:model.live="synthesisAnswerIds" class="mr-2" />
                                        @endif
                                        <span class="text-xs text-gray-500">Pengguna #{{ $answer->author_id }} · Rev {{ $answer->revision }}</span>
                                        <p class="mt-2 whitespace-pre-wrap">{{ $answer->content }}</p>
                                    </label>
                                @empty
                                    <p class="text-sm text-gray-500">Belum ada jawaban.</p>
                                @endforelse
                            </div>
                            @if(($isManager || $isInstanceOwner) && $selectedInstance->status === 'open')
                            <form wire:submit.prevent="synthesize" class="mt-4 space-y-2">
                                <label class="text-sm font-medium" for="rka-synthesis-text">Draf sintesis dari jawaban terbaru (wajib diperiksa dan dapat diedit)</label>
                                <textarea id="rka-synthesis-text" wire:model="synthesisText" rows="4" class="w-full border rounded-lg p-2 dark:bg-gray-900"></textarea>
                                @if($answers->isNotEmpty())
                                    <x-filament::button type="button" color="gray" wire:click="refreshSynthesisDraft"
                                        wire:confirm="Ganti draf sintesis yang belum disimpan dengan jawaban terbaru?">Muat draf dari jawaban terbaru</x-filament::button>
                                    <button class="px-4 py-2 bg-primary-600 text-white rounded-lg">Ajukan Sintesis</button>
                                @else
                                    <p class="text-xs text-gray-500">Menunggu jawaban sebagai sumber sintesis.</p>
                                @endif
                            </form>
                            @endif
                            <div class="mt-4 space-y-2">
                                <h4 class="font-medium text-sm">Bukti jawaban</h4>
                                @forelse($evidence as $document)
                                    <div class="border dark:border-gray-600 rounded-lg p-2 flex flex-wrap gap-3 justify-between text-sm">
                                        <span>{{ $document->original_name }} · {{ $document->status }}</span>
                                        <div class="flex gap-2">
                                            <a class="underline" href="{{ route('rka-platform.evidence.download', ['evidence' => $document->id]) }}">Unduh</a>
                                            @if($canReview && $document->status === 'pending' && $document->uploaded_by !== auth()->id())
                                                <button type="button" wire:click="verifyEvidence({{ $document->id }})" class="border rounded px-2">Verifikasi</button>
                                            @endif
                                        </div>
                                    </div>
                                @empty
                                    <p class="text-xs text-gray-500">Belum ada bukti yang terunggah.</p>
                                @endforelse
                            </div>
                            <h4 class="font-medium text-sm mt-5">Riwayat sintesis</h4>
                            @foreach($syntheses as $synthesis)
                                <div class="border dark:border-gray-600 rounded-lg p-3 my-2 text-sm">
                                    <div class="flex justify-between"><span>Versi {{ $synthesis->version }}</span><span>{{ $synthesis->status }}</span></div>
                                    <p class="whitespace-pre-wrap my-2">{{ $synthesis->content }}</p>
                                    @if($synthesis->status === 'pending_review' && $selectedInstance->status === 'open')
                                        @if(!\App\Services\RkaPlatform\SynthesisDraftService::sourcesCurrent($synthesis->source_answer_ids,$answers->pluck('id')->all()))
                                            <p class="text-xs text-amber-700 dark:text-amber-300">Sumber jawaban sudah berubah. Penanggung jawab perlu menyusun ulang sintesis.</p>
                                        @elseif($canReview && $synthesis->author_id !== auth()->id())
                                            <button wire:click="verifySynthesis({{ $synthesis->id }})" class="px-3 py-1 border rounded-lg">Verifikasi (jika berwenang)</button>
                                        @endif
                                    @endif
                                </div>
                            @endforeach
                        @else
                            <p class="text-sm text-gray-500">Pilih pertanyaan di kiri untuk mengisi jawaban, membuat sintesis, dan melihat hasil review.</p>
                        @endif
                    </div>
                </div>

                @if($instanceId)
                    <details wire:ignore.self class="rounded-xl bg-white dark:bg-gray-800 shadow p-5">
                        <summary class="font-semibold cursor-pointer">Undangan Kontributor</summary>
                        @if($isManager || $isInstanceOwner)
                            <form wire:submit.prevent="invite" class="flex flex-wrap gap-3 items-end mt-4">
                                <div><label class="block text-sm mb-1">Pengguna</label>
                                    <select wire:model="inviteUserId" class="border rounded-lg p-2 dark:bg-gray-900">
                                        <option value="">Pilih anggota</option>
                                        @foreach($users as $user)<option value="{{ $user->id }}">{{ $user->name }}</option>@endforeach
                                    </select></div>
                                <div><label class="block text-sm mb-1">Masa berlaku (hari)</label>
                                    <input type="number" min="1" max="30" wire:model="inviteDays" class="w-24 border rounded-lg p-2 dark:bg-gray-900" /></div>
                                <button class="px-4 py-2 bg-primary-600 text-white rounded-lg">Undang</button>
                            </form>
                        @endif
                        @forelse($invitations as $invitation)
                            <div class="flex flex-wrap gap-2 justify-between items-center border-b dark:border-gray-600 py-3 text-sm">
                                <span>Pengguna #{{ $invitation->invited_user_id }} · {{ $invitation->status }} · berlaku sampai {{ $invitation->expires_at->format('d M Y') }}</span>
                                @if($invitation->invited_user_id === auth()->id() && $invitation->status === 'invited')
                                    <button type="button" wire:click="acceptInvite({{ $invitation->id }})" class="px-3 py-1 border rounded-lg">Terima undangan</button>
                                @endif
                                @if(($isManager || $isInstanceOwner) && in_array($invitation->status, ['invited','accepted','completed']))
                                    <button type="button" wire:click="revokeInvite({{ $invitation->id }})" class="px-3 py-1 border rounded-lg">Cabut</button>
                                @endif
                            </div>
                        @empty
                            <p class="mt-3 text-sm text-gray-500">Belum ada undangan.</p>
                        @endforelse
                    </details>
                @endif

                @if($canPrepareUnitBudget ?? false)
                    <details wire:ignore.self open x-data x-on:rka-budget-draft-editing.window="$el.open = true; $nextTick(() => document.getElementById('budget-draft-name')?.focus())" class="rounded-xl bg-white dark:bg-gray-800 shadow p-5">
                        <summary class="font-semibold cursor-pointer">Anggaran unit saya</summary>
                        @if($cycleCurrent?->status === 'draft')
                            @if($budgetCategories)
                                @include('filament.pages.partials.rka-budget-draft-form')
                                @include('filament.pages.partials.rka-budget-import')
                            @else
                                <p class="mt-2 text-sm">Keuangan perlu menetapkan kategori sebelum unit menyusun anggaran.</p>
                            @endif
                        @endif
                        <div class="mt-3 space-y-2">
                            <label class="block text-sm">Cari anggaran<input wire:model.live.debounce.350ms="budgetDraftSearch" maxlength="180" placeholder="Uraian atau akun" class="w-full rounded-lg border p-2 dark:bg-gray-900" /></label>
                            <p class="text-xs text-gray-500">Maksimal 30 hasil terbaru</p>
                            @forelse($unitBudgets as $line)
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <div class="min-w-0">
                                        <p class="text-sm">{{ $line->name }} · {{ \App\Support\RkaDecimal::display($line->amount) }} · {{ $line->status === 'approved' ? 'Disetujui' : 'Draf' }}</p>
                                        @if($cycleCurrent && array_key_exists(\App\Services\RkaPlatform\BudgetActivityPlan::KEY,$line->metadata ?? []))
                                            @php $activity = \App\Services\RkaPlatform\BudgetActivityPlan::read($cycleCurrent,$line->metadata[\App\Services\RkaPlatform\BudgetActivityPlan::KEY]); @endphp
                                            <p class="text-xs">Pelaksanaan: {{ $activity ? implode(', ',$activity) : 'Jadwal tidak valid' }}</p>
                                        @endif
                                    </div>
                                    @if($line->status === 'draft' && $cycleCurrent?->status === 'draft' && $budgetCategories)
                                        <x-filament::button type="button" color="gray" size="sm" wire:click="beginBudgetDraftEdit({{ $line->id }})">Koreksi draf</x-filament::button>
                                    @endif
                                </div>
                            @empty
                                <p class="text-sm text-gray-500">Belum ada anggaran unit.</p>
                            @endforelse
                        </div>
                    </details>
                @endif

                @if($isFinance)
                    <details wire:ignore.self id="rka-finance-workflow" tabindex="-1" open class="rounded-xl bg-white dark:bg-gray-800 shadow p-5">
                        <summary class="font-semibold cursor-pointer">Ringkasan Anggaran — Pratinjau Sebelum Sharing Budget</summary>
                        <form wire:submit.prevent="saveBudgetProfile" class="space-y-2 mt-3">
                            <label class="text-sm font-medium block">Kategori pendapatan dan belanja untuk siklus ini</label>
                            <p class="text-xs text-gray-500">Gunakan kode kategori yang berlaku di organisasi Anda, pisahkan dengan koma. Profil baru dapat disimpan sebelum anggaran disetujui.</p>
                            @if($canPreviewLegacy && $cycleCurrent?->status==='draft' && !$budgetCategories)
                                <x-filament::button type="button" color="gray" size="sm" wire:click="loadLegacyCategories" wire:confirm="Isi formulir kategori dari master lama? Isian belum disimpan akan diganti.">Gunakan kategori lama</x-filament::button>
                                <p class="text-xs text-gray-500">Kode kategori aktif disalin ke formulir saja. Periksa jenis investasi dan sharing, lalu simpan. Siklus baru berikutnya memakai kategori siklus sebelumnya.</p>
                            @endif
                            <div class="grid md:grid-cols-2 gap-3">
                                <div><label class="block text-xs mb-1">Kategori pendapatan</label><input wire:model="budgetIncomeCategories" class="w-full border rounded-lg p-2 dark:bg-gray-900" placeholder="Contoh: TUITION, GRANT" /></div>
                                <div><label class="block text-xs mb-1">Kategori belanja (biaya dan investasi)</label><input wire:model="budgetExpenseCategories" class="w-full border rounded-lg p-2 dark:bg-gray-900" placeholder="Contoh: SALARY, OPERATIONS" /></div>
                                <div><label class="block text-xs mb-1">Pendapatan yang dikecualikan (opsional)</label><input wire:model="budgetExcludedIncomeCategories" class="w-full border rounded-lg p-2 dark:bg-gray-900" placeholder="Harus termasuk kategori pendapatan" /></div>
                                <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="budgetSharingAlreadyInExpense" /> Biaya bersama sudah tercakup dalam kategori biaya</label>
                                <div>
                                    <label class="block text-xs mb-1">Klasifikasi investasi</label>
                                    <select aria-label="Klasifikasi investasi" wire:model.live="budgetInvestmentMode" class="w-full border rounded-lg p-2 dark:bg-gray-900">
                                        <option value="unclassified">Belum dipisahkan (kompatibilitas)</option>
                                        <option value="none">Tidak ada kategori investasi</option>
                                        <option value="split">Pisahkan investasi dari biaya</option>
                                    </select>
                                    @if($budgetInvestmentMode === 'split')
                                        <label class="block text-xs mt-2 mb-1">Kode kategori investasi</label>
                                        <input aria-label="Kode kategori investasi" wire:model="budgetInvestmentCategories" class="w-full border rounded-lg p-2 dark:bg-gray-900" placeholder="Contoh: INVESTMENT" />
                                        <p class="text-xs text-gray-500">Harus termasuk kategori belanja. Hanya ditetapkan sekali sebelum anggaran disetujui.</p>
                                    @endif
                                </div>
                            </div>
                            <details wire:ignore.self class="border dark:border-gray-600 rounded-lg p-3">
                                <summary class="cursor-pointer text-xs">Pengaturan lanjutan (JSON, opsional)</summary>
                                <label class="flex gap-2 items-center mt-3 text-sm"><input type="checkbox" wire:model.live="budgetAdvanced" /> Gunakan format JSON saat menyimpan</label>
                                @if($budgetAdvanced)
                                    <textarea wire:model="budgetProfileJson" rows="4" class="w-full border rounded-lg p-2 mt-3 font-mono text-xs dark:bg-gray-900"></textarea>
                                @endif
                            </details>
                            @error('budgetProfileJson')<p class="text-sm text-danger-600" role="alert">{{ $message }}</p>@enderror
                            <button type="submit" class="px-4 py-2 bg-primary-600 text-white rounded-lg">Simpan Klasifikasi Anggaran</button>
                        </form>
                        @if($budgetPreview)
                            <div class="mt-4 space-y-2">
                                <p class="text-xs text-amber-700 font-medium">{{ $budgetPreview['warning'] }}</p>
                                <p class="text-xs text-gray-500">Draft: {{ $budgetPreview['pending_lines'] }} baris; kategori tidak dipetakan: {{ $budgetPreview['unmapped_lines'] }} baris; Cost Pool belum direkonsiliasi: {{ $budgetPreview['shared_pools'] }}.</p>
                                <div class="overflow-x-auto"><table class="w-full text-sm">
                                    <thead><tr class="text-left"><th class="p-2">Unit</th><th class="p-2">Pendapatan</th><th class="p-2">Biaya langsung</th><th class="p-2">Surplus sebelum sharing</th>@if(isset($budgetPreview['investment']))<th class="p-2">Investasi</th><th class="p-2">Selisih setelah investasi</th>@endif</tr></thead>
                                    <tbody>
                                        @foreach($budgetPreview['rows'] as $budgetRow)
                                            <tr class="border-t dark:border-gray-700"><td class="p-2">{{ $budgetRow['unit'] }}</td>
                                                <td class="p-2">{{ $budgetRow['income'] }}</td>
                                                <td class="p-2">{{ $budgetRow['cost'] }}</td>
                                                <td class="p-2">{{ $budgetRow['surplus_before_sharing'] }}</td>
                                                @if(isset($budgetRow['investment']))<td class="p-2">{{ $budgetRow['investment'] }}</td><td class="p-2">{{ $budgetRow['balance_after_investment'] }}</td>@endif
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table></div>
                                <p class="text-sm font-semibold">Total organisasi: {{ $budgetPreview['surplus_before_sharing'] }} (sebelum biaya bersama)</p>
                                @if(isset($budgetPreview['investment']))
                                    <p class="text-sm">Investasi: {{ $budgetPreview['investment'] }} · Selisih setelah investasi (sebelum sharing): {{ $budgetPreview['balance_after_investment'] }}</p>
                                @endif
                            </div>
                        @endif
                        @if($cycleCurrent?->status === 'draft')
                            <details wire:ignore.self class="mt-4 rounded-lg border p-3 dark:border-gray-600">
                                <summary class="cursor-pointer text-sm font-medium">Asumsi proyeksi kas (opsional)</summary>
                                <form wire:submit.prevent="saveCashProjection" class="mt-3 space-y-3">
                                    <p class="text-xs text-gray-500">Gunakan jadwal anggaran yang sudah diisi. Tidak perlu memasukkan ulang nominal per bulan. Skenario proyeksi kas, bukan realisasi bank. Tambahkan hanya arus yang memang belum tercakup dalam anggaran.</p>
                                    <label class="flex items-start gap-2 text-sm"><input type="checkbox" wire:model.live="cashProjectionConfirmed" /> Konfirmasi bahwa jadwal anggaran mencerminkan waktu penerimaan/pembayaran kas dan rincian tambahan tidak dihitung ganda</label>
                                    @if($cashProjectionConfirmed)
                                        <div class="grid gap-3 md:grid-cols-2">
                                            <div><label class="block text-xs mb-1">Saldo awal kas ({{ $orgCurrency }})</label><input aria-label="Saldo awal kas" wire:model="cashOpeningBalance" inputmode="decimal" class="w-full rounded-lg border p-2 dark:bg-gray-900" placeholder="0.00" /></div>
                                            <div><label class="block text-xs mb-1">Referensi saldo awal</label><input aria-label="Referensi saldo awal" wire:model="cashOpeningReference" maxlength="180" class="w-full rounded-lg border p-2 dark:bg-gray-900" placeholder="Contoh: posisi kas per 31 Desember" /></div>
                                        </div>
                                        <label class="block text-xs">Kode kategori nonkas (opsional, dipisah koma)<input wire:model="cashNoncashCategories" aria-label="Kategori nonkas" class="w-full rounded-lg border p-2 dark:bg-gray-900" placeholder="Contoh: PENYUSUTAN" /></label>
                                        <p class="text-xs text-gray-500">Gunakan kategori yang seluruhnya nonkas. Investasi harus terklasifikasi dan jadwal kas harus lengkap.</p>
                                        @php
                                            $sharingExtra = '0.00';
                                            foreach ($pools as $cashPool) {
                                                $cashPool = $pendingPoolRevisions->get($cashPool->id)?->baselinePool() ?? $cashPool;
                                                $sharingExtra = bcadd($sharingExtra,$cashPool->amount,2);
                                            }
                                            $storedProfile = \App\Services\RkaPlatform\BudgetSummaryService::profileFor($cycleCurrent);
                                            $sharingSeparate = !($storedProfile['sharing_already_in_expense'] ?? false) && bccomp($sharingExtra,'0',2)>0;
                                        @endphp
                                        @if($sharingSeparate || $cashSharingInternal)
                                            <div class="rounded-lg border p-3 space-y-2 dark:border-gray-600">
                                                <p class="text-sm font-medium">Sharing terpisah: {{ \App\Support\RkaDecimal::display($sharingExtra) }} {{ $orgCurrency }}</p>
                                                <p class="text-xs text-gray-500">Jika merupakan pembayaran tambahan, jadwalkan seluruh nominal pada rincian arus kas di bawah. Jika hanya alokasi internal, konfirmasikan tidak ada kas tambahan.</p>
                                                <label class="flex items-start gap-2 text-sm"><input type="checkbox" wire:model.live="cashSharingInternal" /> Sharing terpisah tidak memerlukan pembayaran kas tambahan</label>
                                                @if($cashSharingInternal)
                                                    <label class="block text-xs">Dasar perlakuan sharing<input wire:model="cashSharingReference" aria-label="Dasar perlakuan sharing" maxlength="180" class="w-full rounded-lg border p-2 dark:bg-gray-900" placeholder="Contoh: alokasi internal, biaya sudah dibayar pusat" /></label>
                                                @endif
                                            </div>
                                        @endif
                                        <details wire:ignore.self class="rounded-lg border p-3 space-y-2 dark:border-gray-600">
                                            <summary class="cursor-pointer text-sm font-medium">Arus kas tambahan ({{ count($cashAdditionalFlows) }} rincian, opsional)</summary>
                                            <p class="text-xs text-gray-500">Hanya penerimaan/pembayaran yang tidak ada dalam jadwal anggaran langsung, dengan referensi yang dapat diperiksa. Nominal tahunan anggaran tidak berubah.</p>
                                            @foreach($cashAdditionalFlows as $index => $flow)
                                                <div wire:key="cash-flow-{{ $index }}" class="rounded-lg border p-2 space-y-2 dark:border-gray-600">
                                                    <div class="grid gap-2 md:grid-cols-2">
                                                        <label class="block text-xs">Jenis arus
                                                            <select aria-label="Jenis arus tambahan {{ $index+1 }}" wire:model="cashAdditionalFlows.{{ $index }}.type" class="w-full rounded-lg border p-2 dark:bg-gray-900">
                                                                <option value="">Pilih jenis</option>
                                                                @foreach(\App\Services\RkaPlatform\PlanningCashProjection::FLOW_TYPES as $code => $definition)
                                                                    @if($code !== 'sharing' || ($sharingSeparate && !$cashSharingInternal) || ($flow['type'] ?? '') === 'sharing')
                                                                        <option value="{{ $code }}">{{ $definition[0] }}</option>
                                                                    @endif
                                                                @endforeach
                                                            </select>
                                                        </label>
                                                        <label class="block text-xs">Bulan
                                                            <select aria-label="Bulan arus tambahan {{ $index+1 }}" wire:model="cashAdditionalFlows.{{ $index }}.month" class="w-full rounded-lg border p-2 dark:bg-gray-900">
                                                                <option value="">Pilih bulan</option>
                                                                @foreach(\App\Services\RkaPlatform\BudgetPeriodPlan::months($cycleCurrent) as $key => $label)
                                                                    <option value="{{ $key }}">{{ $label }}</option>
                                                                @endforeach
                                                            </select>
                                                        </label>
                                                        <label class="block text-xs">Nominal<input wire:model="cashAdditionalFlows.{{ $index }}.amount" aria-label="Nominal arus tambahan {{ $index+1 }}" inputmode="decimal" class="w-full rounded-lg border p-2 dark:bg-gray-900" /></label>
                                                        <label class="block text-xs">Referensi<input wire:model="cashAdditionalFlows.{{ $index }}.reference" aria-label="Referensi arus tambahan {{ $index+1 }}" maxlength="180" class="w-full rounded-lg border p-2 dark:bg-gray-900" /></label>
                                                    </div>
                                                    <button type="button" wire:click="removeCashFlow({{ $index }})" class="text-sm underline text-gray-600 dark:text-gray-300">Hapus rincian {{ $index+1 }}</button>
                                                </div>
                                            @endforeach
                                            @if(count($cashAdditionalFlows) < \App\Services\RkaPlatform\PlanningCashProjection::MAX_FLOWS)
                                                <button type="button" wire:click="addCashFlow" class="rounded-lg border px-3 py-2 text-sm">Tambah arus kas</button>
                                            @endif
                                        </details>
                                    @endif
                                    @error('cashProjection')<p role="alert" class="text-sm text-danger-600">{{ $message }}</p>@enderror
                                    @error('cashOpeningBalance')<p role="alert" class="text-sm text-danger-600">{{ $message }}</p>@enderror
                                    @error('cashOpeningReference')<p role="alert" class="text-sm text-danger-600">{{ $message }}</p>@enderror
                                    @error('cashNoncashCategories')<p role="alert" class="text-sm text-danger-600">{{ $message }}</p>@enderror
                                    @error('cashAdditionalFlows')<p role="alert" class="text-sm text-danger-600">{{ $message }}</p>@enderror
                                    @error('cashSharingReference')<p role="alert" class="text-sm text-danger-600">{{ $message }}</p>@enderror
                                    <button type="submit" class="rounded-lg bg-primary-600 px-4 py-2 text-white">Simpan Asumsi Kas</button>
                                </form>
                            </details>
                        @endif
                    </details>
                    <details wire:ignore.self x-data x-on:rka-budget-revision-focused.window="$el.open = true"
                        x-on:rka-sharing-pool-focused.window="$el.open = true"
                        x-on:rka-budget-import-review-focused.window="$el.open = true; $nextTick(() => document.getElementById('rka-import-review')?.focus())"
                        x-on:rka-budget-review-focused.window="
                            const id = $event.detail.id;
                            $el.open = true;
                            $nextTick(() => {
                                const row = document.getElementById('rka-budget-review-' + id);
                                if (row) { row.focus({ preventScroll: true }); row.scrollIntoView({ block: 'center' }); }
                            });
                        " class="rounded-xl bg-white dark:bg-gray-800 shadow p-5">
                        <summary class="font-semibold cursor-pointer">Anggaran dan Sharing Budget</summary>
                        @if(isset($importReview))
                            @include('filament.pages.partials.rka-budget-import-review')
                        @endif
                        <label class="mt-4 block text-sm">Cari anggaran<input wire:model.live.debounce.350ms="budgetDraftSearch" maxlength="180" placeholder="Uraian atau akun" class="w-full rounded-lg border p-2 dark:bg-gray-900" /></label>
                        <div class="mt-4 space-y-3" aria-label="Baris anggaran terakhir">
                            <h4 class="font-medium text-sm">Baris Anggaran Terakhir</h4>
                            @error('budget') <p class="text-sm text-danger-600" role="alert">{{ $message }}</p> @enderror
                            @error('budgetDraft') <p class="text-sm text-danger-600" role="alert">{{ $message }}</p> @enderror
                            @forelse($budgets as $budget)
                                @php
                                    $cycleAcceptsApproval = $cycleCurrent?->status === 'draft';
                                    $isOwnDraft = $budget->isMaker((int) auth()->id());
                                    $canApproveLine = $isFinance && $cycleAcceptsApproval && $budget->status === 'draft' && !$isOwnDraft;
                                @endphp
                                <article id="rka-budget-review-{{ $budget->id }}" tabindex="-1"
                                    aria-labelledby="rka-budget-title-{{ $budget->id }}"
                                    class="flex flex-wrap items-center justify-between gap-3 rounded-lg border p-3 text-sm dark:border-gray-600 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600"
                                    wire:key="budget-review-{{ $budget->id }}">
                                    <div class="min-w-0 space-y-1">
                                        <h5 id="rka-budget-title-{{ $budget->id }}" class="font-medium break-words">{{ $budget->name }}</h5>
                                        <p class="text-xs text-gray-700 dark:text-gray-200">Unit: {{ $budget->unit_id ? ($units->firstWhere('id', $budget->unit_id)?->name ?? 'Tidak tercatat') : 'Tanpa unit' }} · Kategori: {{ $budget->category }}</p>
                                        @php $detail = \App\Services\RkaPlatform\BudgetDetail::effective($budget->metadata, $budget->amount); @endphp
                                        @if($budget->account_code || $detail['group'] || $detail['quantity'] !== '' || $detail['calculation'] === 'Nominal revisi')
                                            <p class="text-xs text-gray-600 dark:text-gray-300">{{ implode(' · ', array_filter([$budget->account_code, $detail['group'], $detail['subgroup']])) }} @if($detail['quantity'] !== '') · {{ \App\Support\RkaDecimal::display($detail['quantity'], 4) }} {{ $detail['measure'] }} × {{ \App\Support\RkaDecimal::display($detail['unit_price'], 4) }} @elseif($detail['calculation'] === 'Nominal revisi') · Nominal revisi @endif</p>
                                        @endif
                                        <p>{{ $budget->amount }} ·
                                            @switch($budget->status)
                                                @case('draft') Draf, belum disetujui @break
                                                @case('approved') Disetujui @break
                                                @default {{ $budget->status }}
                                            @endswitch
                                        </p>
                                        @if($cycleCurrent && array_key_exists(\App\Services\RkaPlatform\BudgetActivityPlan::KEY,$budget->metadata ?? []))
                                            @php $activity = \App\Services\RkaPlatform\BudgetActivityPlan::read($cycleCurrent,$budget->metadata[\App\Services\RkaPlatform\BudgetActivityPlan::KEY]); @endphp
                                            <p class="text-xs">Pelaksanaan: {{ $activity ? implode(', ',$activity) : 'Jadwal tidak valid' }}</p>
                                        @endif
                                        @if($cycleCurrent && $budget->period_amounts)
                                            @php $plan = \App\Services\RkaPlatform\BudgetPeriodPlan::read($cycleCurrent, $budget->period_amounts, $budget->amount); @endphp
                                            <details class="text-xs">
                                                <summary class="cursor-pointer font-medium">Rencana bulanan</summary>
                                                @if($plan !== null)
                                                    <div class="grid gap-1 sm:grid-cols-2">
                                                        @foreach($plan as $period => $planned)
                                                            @if(bccomp($planned, '0', 2) > 0)
                                                                <p>{{ $period }} · {{ \App\Support\RkaDecimal::display($planned) }}</p>
                                                            @endif
                                                        @endforeach
                                                    </div>
                                                @else
                                                    <p class="text-amber-700 dark:text-amber-300">Rincian bulan belum valid; tidak digunakan sebagai target Monev.</p>
                                                @endif
                                            </details>
                                        @endif
                                        <p id="budget-next-{{ $budget->id }}" class="text-xs text-gray-700 dark:text-gray-200">
                                            @if($budget->status === 'draft' && !$cycleAcceptsApproval)
                                                Persetujuan tidak tersedia karena siklus sudah ditutup.
                                            @elseif($budget->status === 'draft' && $isOwnDraft)
                                                Menunggu pemeriksa independen. Anda tidak dapat menyetujui draf sendiri.
                                            @elseif($budget->status === 'draft' && !$budget->created_by)
                                                Penyusun belum tercatat.
                                            @elseif($canApproveLine)
                                                Anda dapat meninjau draf ini.
                                            @endif
                                        </p>
                                    </div>
                                    @if($cycleAcceptsApproval && $budget->status === 'draft')
                                        <a href="#budget-draft-name" wire:click.prevent="beginBudgetDraftEdit({{ $budget->id }})" class="text-sm font-medium text-primary-600 underline">Koreksi draf</a>
                                    @endif
                                    @if($canApproveLine)
                                        <button type="button" wire:click="approveBudget({{ $budget->id }}, '{{ \App\Services\RkaPlatform\FinancialApprovalService::reviewFingerprint($budget,$cycleCurrent) }}')" aria-describedby="budget-next-{{ $budget->id }}"
                                            class="min-h-11 rounded-lg bg-primary-600 px-4 py-2 font-medium text-white">Setujui anggaran</button>
                                    @endif
                                </article>
                            @empty
                                <p class="text-sm text-gray-500">Belum ada baris anggaran untuk siklus ini.</p>
                            @endforelse
                        </div>
                        <div class="mt-4 space-y-3">
                            @if($org->currency === 'IDR' && $cycleCurrent)
                                <details wire:ignore.self x-data="{ simulationFresh: true }" x-on:rka-budget-simulated.window="simulationFresh = true"
                                    class="rounded-lg border p-3 dark:border-gray-600">
                                    <summary class="min-h-11 cursor-pointer py-2 font-medium">Simulasi perubahan anggaran</summary>
                                    @php $rupiah = static fn ($value) => 'Rp '.\App\Support\RkaDecimal::display($value); @endphp
                                    <div class="space-y-3">
                                        <p class="text-sm text-gray-700 dark:text-gray-200">Simulasi saja. Tidak mengubah anggaran. Jika diperlukan, ajukan hasilnya untuk diperiksa secara independen.</p>
                                        <form wire:submit.prevent="simulateBudgetChanges"
                                            data-search="{{ $budgetSimulationSearch }}" data-unit="{{ $budgetSimulationUnit }}" data-destination="{{ $budgetSimulationDestination }}"
                                            x-on:input="if ($event.target.id !== 'budget-simulation-search') simulationFresh = false"
                                            x-on:change="if ($event.target.id !== 'budget-simulation-search') simulationFresh = false"
                                            class="space-y-3">
                                            <div>
                                                <label class="block text-sm font-medium" for="budget-simulation-unit">Unit simulasi</label>
                                                <select id="budget-simulation-unit" wire:model.live="budgetSimulationUnit" class="w-full rounded-lg border p-2 dark:bg-gray-900">
                                                    <option value="">Pilih unit</option>
                                                    @foreach($units as $unit)
                                                        <option value="{{ $unit->id }}">{{ $unit->name }}</option>
                                                    @endforeach
                                                </select>
                                                @error('budgetSimulationUnit') <p class="text-sm text-danger-600" role="alert">{{ $message }}</p> @enderror
                                            </div>
                                            @if($budgetSimulationUnit)
                                                <label class="flex items-start gap-2 text-sm">
                                                    <input type="checkbox" wire:model.live="budgetSimulationActivityOnly" /> Hanya koreksi jadwal kegiatan
                                                </label>
                                                @if($budgetSimulationActivityOnly)
                                                    <p class="text-xs text-gray-600 dark:text-gray-300">Nominal dan alokasi pembayaran tetap. Pilih kegiatan dan bulan pelaksanaan baru.</p>
                                                @endif
                                                @if(!$budgetSimulationActivityOnly && ($units->where('active', true)->contains(fn ($unit) => (string) $unit->id !== $budgetSimulationUnit) || $budgetSimulationDestination !== ''))
                                                <div>
                                                    <label class="block text-sm font-medium" for="budget-simulation-destination">Transfer ke unit lain (opsional)</label>
                                                    <select id="budget-simulation-destination" wire:model.live="budgetSimulationDestination"
                                                        wire:loading.attr="disabled" wire:target="budgetSimulationUnit,budgetSimulationSearch,budgetSimulationLines.0.id,budgetSimulationLines.1.id"
                                                        class="w-full rounded-lg border p-2 dark:bg-gray-900">
                                                        <option value="">Tidak, revisi dalam unit ini</option>
                                                        @foreach($units->where('active', true) as $unit)
                                                            @if((string) $unit->id !== $budgetSimulationUnit)
                                                                <option value="{{ $unit->id }}">{{ $unit->name }}</option>
                                                            @endif
                                                        @endforeach
                                                    </select>
                                                    @error('budgetSimulationDestination') <p class="text-sm text-danger-600" role="alert">{{ $message }}</p> @enderror
                                                    @if($budgetSimulationDestination !== '')
                                                        <p class="text-xs text-gray-600 dark:text-gray-300">Pilih baris belanja asal dan tujuan yang telah disetujui serta dipetakan. Cukup isi satu nominal transfer; total pagu tidak berubah.</p>
                                                    @endif
                                                </div>
                                                @endif
                                                <div>
                                                    <label class="block text-sm font-medium" for="budget-simulation-search">Cari baris disetujui</label>
                                                    <input id="budget-simulation-search" wire:key="simulation-search-{{ $budgetSimulationUnit }}-{{ $budgetSimulationDestination }}" type="search" wire:model.live.debounce.350ms="budgetSimulationSearch" maxlength="80"
                                                        wire:loading.attr="disabled" wire:target="budgetSimulationUnit,budgetSimulationDestination,budgetSimulationLines.0.id,budgetSimulationLines.1.id"
                                                        placeholder="Nama, kategori, atau #ID" class="w-full rounded-lg border p-2 dark:bg-gray-900" />
                                                    <p class="text-xs text-gray-600 dark:text-gray-300">Menampilkan hingga 30 hasil dan pilihan Anda. Gunakan titik untuk desimal, misalnya 1234.56.</p>
                                                </div>
                                                @foreach([0, 1] as $index)
                                                    @php
                                                        $selectedId = data_get($budgetSimulationLines, $index.'.id');
                                                        $transferMode = $budgetSimulationDestination !== '';
                                                        $lineChoices = $transferMode && $index === 1 ? $budgetDestinationChoices : $budgetSimulationChoices;
                                                        $approvedLine = $lineChoices->first(fn ($line) => (string) $line->id === $selectedId && array_key_exists('amount', $line->getAttributes()));
                                                        $hasSchedule = $approvedLine && \App\Services\RkaPlatform\BudgetPeriodPlan::hasSchedule($approvedLine->period_amounts);
                                                        $schedule = $hasSchedule ? \App\Services\RkaPlatform\BudgetPeriodPlan::read($cycleCurrent, $approvedLine->period_amounts, $approvedLine->amount) : null;
                                                    @endphp
                                                    <fieldset class="grid min-w-0 gap-2 rounded-lg border p-3 sm:grid-cols-2 dark:border-gray-600">
                                                        <legend class="px-1 text-sm font-medium">{{ $transferMode ? ($index === 0 ? 'Anggaran asal' : 'Anggaran tujuan') : 'Baris '.($index + 1).($index ? ' (opsional)' : '') }}</legend>
                                                        <div>
                                                            <label class="block text-xs font-medium" for="budget-simulation-line-{{ $index }}">Anggaran disetujui {{ $index + 1 }}</label>
                                                            <select id="budget-simulation-line-{{ $index }}" wire:model.live="budgetSimulationLines.{{ $index }}.id"
                                                                wire:loading.attr="disabled" wire:target="budgetSimulationSearch,budgetSimulationUnit,budgetSimulationDestination"
                                                                class="w-full min-w-0 rounded-lg border p-2 dark:bg-gray-900 disabled:opacity-60">
                                                                <option value="">Pilih baris anggaran</option>
                                                                @foreach($lineChoices as $line)
                                                                    <option value="{{ $line->id }}">{{ $line->name }} · {{ $line->category }} · #{{ $line->id }}</option>
                                                                @endforeach
                                                            </select>
                                                            <p id="budget-simulation-baseline-{{ $index }}" class="mt-1 text-xs text-gray-600 dark:text-gray-300" aria-live="polite" aria-atomic="true">
                                                                @if($approvedLine)
                                                                    <span wire:loading.remove wire:target="budgetSimulationLines.{{ $index }}.id,budgetSimulationUnit">Nilai disetujui saat ini: {{ $rupiah($approvedLine->amount) }}</span>
                                                                @endif
                                                            </p>
                                                        </div>
                                                        @if($budgetSimulationActivityOnly && $approvedLine)
                                                            @php
                                                                $activityRaw = $approvedLine->metadata[\App\Services\RkaPlatform\BudgetActivityPlan::KEY] ?? null;
                                                                $activityCurrent = \App\Services\RkaPlatform\BudgetActivityPlan::read($cycleCurrent,$activityRaw);
                                                            @endphp
                                                            <div class="space-y-2 sm:col-span-2" wire:key="revision-activity-{{ $index }}-{{ $selectedId }}">
                                                                <p class="text-xs">Pelaksanaan saat ini: {{ $activityCurrent ? implode(', ',$activityCurrent) : ($activityRaw !== null ? 'Tidak valid' : 'Belum ditetapkan') }}</p>
                                                                <label class="block text-sm">Jadwal kegiatan baru {{ $index+1 }}
                                                                    <select aria-label="Jadwal kegiatan baru {{ $index+1 }}" wire:model.live="budgetSimulationLines.{{ $index }}.activity_mode" class="w-full rounded-lg border p-2 dark:bg-gray-900">
                                                                        <option value="explicit">Pilih bulan pelaksanaan</option>
                                                                        <option value="budget">Salin bulan alokasi anggaran</option>
                                                                        <option value="none">Tidak ditetapkan</option>
                                                                    </select>
                                                                </label>
                                                                @if(data_get($budgetSimulationLines,$index.'.activity_mode') === 'explicit')
                                                                    <div class="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-4">
                                                                        @foreach(\App\Services\RkaPlatform\BudgetPeriodPlan::months($cycleCurrent) as $month=>$label)
                                                                            <label class="flex items-center gap-2 text-xs">
                                                                                <input type="checkbox" wire:model="budgetSimulationLines.{{ $index }}.activity_months" value="{{ $month }}" aria-label="Kegiatan {{ $index+1 }} {{ $month }}" /> {{ $label }}
                                                                            </label>
                                                                        @endforeach
                                                                    </div>
                                                                @endif
                                                            </div>
                                                        @endif
                                                        @if(!$budgetSimulationActivityOnly && (($transferMode && $index === 0) || (!$transferMode && !$hasSchedule)))
                                                        <div>
                                                            <label class="block text-xs font-medium" for="budget-simulation-amount-{{ $index }}">{{ $transferMode ? 'Nominal transfer (IDR)' : 'Nilai baru setelah perubahan (IDR)' }}</label>
                                                            <input id="budget-simulation-amount-{{ $index }}" type="text" inputmode="decimal" maxlength="18"
                                                                aria-describedby="budget-simulation-baseline-{{ $index }}" wire:model="budgetSimulationLines.{{ $index }}.amount"
                                                                class="w-full rounded-lg border p-2 dark:bg-gray-900" />
                                                        </div>
                                                        @endif
                                                        @if($hasSchedule && !$budgetSimulationActivityOnly)
                                                            @if($schedule === null)
                                                                <p class="text-xs text-amber-700 dark:text-amber-300 sm:col-span-2">Rencana bulanan belum valid. Baris ini tidak dapat direvisi hingga sumber dikoreksi.</p>
                                                            @elseif($transferMode)
                                                                <div class="sm:col-span-2" wire:key="transfer-month-{{ $index }}-{{ $selectedId }}">
                                                                    <label for="budget-simulation-month-{{ $index }}" class="block text-xs font-medium">Bulan penyesuaian {{ $index === 0 ? 'asal' : 'tujuan' }}</label>
                                                                    <select id="budget-simulation-month-{{ $index }}" wire:model="budgetSimulationLines.{{ $index }}.month" class="w-full rounded-lg border p-2 dark:bg-gray-900">
                                                                        <option value="">Pilih bulan</option>
                                                                        @foreach(\App\Services\RkaPlatform\BudgetPeriodPlan::months($cycleCurrent) as $month => $label)
                                                                            @if($index !== 0 || bccomp($schedule[$month], '0', 2) > 0)
                                                                                <option value="{{ $month }}">{{ $label }} · {{ $rupiah($schedule[$month]) }}</option>
                                                                            @endif
                                                                        @endforeach
                                                                    </select>
                                                                </div>
                                                            @else
                                                                <div class="space-y-2 sm:col-span-2" wire:key="revision-periods-{{ $index }}-{{ $selectedId }}">
                                                                    <p class="text-sm font-medium">Ubah rencana bulanan</p>
                                                                    <p class="text-xs text-gray-600 dark:text-gray-300">Jadwal disetujui sudah terisi. Ubah bulan yang diperlukan; total usulan dihitung otomatis, termasuk jika hanya memindahkan jadwal.</p>
                                                                    <div class="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-4">
                                                                        @foreach(\App\Services\RkaPlatform\BudgetPeriodPlan::months($cycleCurrent) as $month => $label)
                                                                            <div>
                                                                                <label for="revision-period-{{ $index }}-{{ $month }}" class="block text-xs">{{ $label }}</label>
                                                                                <input id="revision-period-{{ $index }}-{{ $month }}" wire:model="budgetSimulationLines.{{ $index }}.periods.{{ $month }}" type="text" inputmode="decimal" maxlength="18" placeholder="0" class="w-full min-w-0 rounded-lg border p-2 dark:bg-gray-900" />
                                                                            </div>
                                                                        @endforeach
                                                                    </div>
                                                                </div>
                                                            @endif
                                                        @endif
                                                    </fieldset>
                                                @endforeach
                                                <button type="submit" wire:loading.attr="disabled" wire:target="simulateBudgetChanges"
                                                    class="min-h-11 rounded-lg bg-primary-600 px-4 py-2 font-medium text-white">Lihat simulasi</button>
                                            @endif
                                            @error('budgetSimulation') <p class="text-sm text-danger-600" role="alert">{{ $message }}</p> @enderror
                                            @error('linePeriods') <p class="text-sm text-danger-600" role="alert">{{ $message }}</p> @enderror
                                            @error('lineActivityMonths') <p class="text-sm text-danger-600" role="alert">{{ $message }}</p> @enderror
                                            @foreach($errors->getMessages() as $field => $messages)
                                                @if(str_starts_with($field, 'budgetSimulationLines.'))
                                                    @foreach($messages as $message)<p class="text-sm text-danger-600" role="alert">{{ $message }}</p>@endforeach
                                                @endif
                                            @endforeach
                                        </form>
                                        <section aria-label="Hasil simulasi anggaran" class="space-y-2">
                                            @if($budgetSimulationResult)
                                                @php
                                                    $signedRupiah = static fn ($value) => (bccomp($value, '0', 2) < 0 ? '−' : (bccomp($value, '0', 2) > 0 ? '+' : '')).$rupiah(ltrim($value, '-'));
                                                @endphp
                                                <h5 class="font-semibold" x-show="simulationFresh">Hasil simulasi (tidak disimpan)</h5>
                                            @endif
                                            <div role="status" aria-label="Total simulasi anggaran" aria-atomic="true">
                                                @if($budgetSimulationResult)
                                                    <p class="text-sm font-medium" x-show="simulationFresh">Total baris dipilih: {{ $rupiah($budgetSimulationResult['baseline']) }}
                                                        → {{ $rupiah($budgetSimulationResult['proposed']) }} · Selisih {{ $signedRupiah($budgetSimulationResult['difference']) }}</p>
                                                @endif
                                            </div>
                                            @if($budgetSimulationResult)
                                                <div class="space-y-2" x-show="simulationFresh">
                                                    @foreach($budgetSimulationResult['rows'] as $row)
                                                        <article class="rounded-lg border p-3 text-sm dark:border-gray-600">
                                                            <h6 class="font-medium">{{ isset($row['unit_name']) ? $row['unit_name'].' · ' : '' }}{{ $row['name'] }} · {{ $row['category'] }} · #{{ $row['id'] }}</h6>
                                                            <dl class="mt-2 grid gap-2 sm:grid-cols-3">
                                                                <div><dt>Anggaran disetujui</dt><dd>{{ $rupiah($row['baseline']) }}</dd></div>
                                                                <div><dt>Usulan</dt><dd>{{ $rupiah($row['proposed']) }}</dd></div>
                                                                <div><dt>Selisih</dt><dd>{{ $signedRupiah($row['difference']) }}</dd></div>
                                                            </dl>
                                                            @include('filament.pages.partials.rka-revision-period-changes', ['row' => $row])
                                                        </article>
                                                    @endforeach
                                                    @if($cycleCurrent->status === 'draft' && collect($budgetSimulationResult['rows'])->contains(fn ($row) => \App\Services\RkaPlatform\BudgetChangePreview::changed($row)))
                                                        <form wire:submit.prevent="submitBudgetRevision" class="space-y-2 border-t pt-3 dark:border-gray-600">
                                                            <label for="budget-revision-reason" class="block text-sm font-medium">Alasan revisi (opsional bila hanya simulasi)</label>
                                                            <textarea id="budget-revision-reason" wire:model="budgetRevisionReason" rows="2" maxlength="1000" class="w-full rounded-lg border p-2 dark:bg-gray-900" placeholder="Isi alasan hanya jika ingin mengajukan revisi"></textarea>
                                                            @error('budgetRevisionReason') <p class="text-sm text-danger-600" role="alert">{{ $message }}</p> @enderror
                                                            <p class="text-xs text-gray-600 dark:text-gray-300">Satu pemeriksa independen perlu menyetujui sebelum perubahan diterapkan.</p>
                                                            <x-filament::button type="submit" wire:loading.attr="disabled" wire:target="submitBudgetRevision">Ajukan revisi</x-filament::button>
                                                        </form>
                                                    @endif
                                                </div>
                                            @endif
                                            @error('budgetRevision') <p class="text-sm text-danger-600" role="alert">{{ $message }}</p> @enderror
                                        </section>
                                    </div>
                                </details>
                            @endif
                            @if($org->currency === 'IDR' || $budgetRevisions->isNotEmpty())
                            <details id="rka-budget-revisions" wire:ignore.self x-data
                                x-on:rka-budget-revision-submitted.window="$el.open = true"
                                x-on:rka-budget-revision-focused.window="
                                    $el.open = true;
                                    const id = $event.detail.id;
                                    $nextTick(() => {
                                        const row = document.getElementById('rka-budget-revision-' + id);
                                        if (row) { row.focus({ preventScroll: true }); row.scrollIntoView({ block: 'center' }); }
                                    });
                                " class="rounded-lg border p-3 dark:border-gray-600">
                                <summary class="min-h-11 cursor-pointer py-2 font-medium">Revisi anggaran ({{ $budgetRevisions->where('status', 'pending')->count() }} menunggu)</summary>
                                <div class="space-y-3">
                                    @error('budgetRevision') <p class="text-sm text-danger-600" role="alert">{{ $message }}</p> @enderror
                                    @forelse($budgetRevisions as $revision)
                                        <article id="rka-budget-revision-{{ $revision->id }}" tabindex="-1" wire:key="budget-revision-{{ $revision->id }}"
                                            class="space-y-2 rounded-lg border p-3 text-sm dark:border-gray-600">
                                            <div class="flex flex-wrap items-center justify-between gap-2">
                                                <h5 class="font-medium">#{{ $revision->id }} · {{ $units->firstWhere('id', $revision->unit_id)?->name ?? 'Unit lama' }}@if($revision->destination_unit_id) → {{ $units->firstWhere('id', $revision->destination_unit_id)?->name ?? 'Unit lama' }} @endif</h5>
                                                <x-filament::badge :color="match($revision->status) { 'approved' => 'success', 'pending' => 'warning', 'rejected' => 'danger', default => 'gray' }">
                                                    {{ match($revision->status) { 'approved' => 'Diterapkan', 'pending' => 'Menunggu keputusan', 'rejected' => 'Ditolak', 'cancelled' => 'Dibatalkan', default => $revision->status } }}
                                                </x-filament::badge>
                                            </div>
                                            <p class="break-words">{{ $revision->reason }}</p>
                                            <p class="text-xs text-gray-600 dark:text-gray-300">Pengusul: {{ $users->firstWhere('id', $revision->requested_by)?->name ?? '#'.$revision->requested_by }} · {{ $revision->created_at->format('d M Y H:i') }}</p>
                                            @foreach($revision->rows as $row)
                                                <div class="rounded-lg bg-gray-50 p-2 dark:bg-gray-900">
                                                    <p class="font-medium break-words">{{ isset($row['unit_name']) ? $row['unit_name'].' · ' : '' }}{{ $row['name'] }} · {{ $row['category'] }} · #{{ $row['id'] }}</p>
                                                    <p>Rp {{ \App\Support\RkaDecimal::display($row['baseline']) }} → Rp {{ \App\Support\RkaDecimal::display($row['proposed']) }} (selisih Rp {{ \App\Support\RkaDecimal::display($row['difference']) }})</p>
                                                    @include('filament.pages.partials.rka-revision-period-changes', ['row' => $row])
                                                </div>
                                            @endforeach
                                            @if($revision->decided_at)
                                                <p class="text-xs text-gray-600 dark:text-gray-300">Keputusan: {{ $users->firstWhere('id', $revision->decided_by)?->name ?? '#'.$revision->decided_by }} · {{ $revision->decided_at->format('d M Y H:i') }}</p>
                                            @endif
                                            @if($revision->status === 'pending')
                                                <div class="flex flex-wrap gap-2">
                                                    @if((int) $revision->requested_by === (int) auth()->id())
                                                        <x-filament::button type="button" color="gray" wire:click="decideBudgetRevision({{ $revision->id }}, 'cancelled')" wire:confirm="Batalkan pengajuan ini?">Batalkan pengajuan</x-filament::button>
                                                    @else
                                                        @if($cycleCurrent?->status === 'draft')
                                                            <x-filament::button type="button" wire:click="decideBudgetRevision({{ $revision->id }}, 'approved')" wire:confirm="Terapkan perubahan yang ditinjau ini?">Setujui dan terapkan</x-filament::button>
                                                        @endif
                                                        <x-filament::button type="button" color="gray" wire:click="decideBudgetRevision({{ $revision->id }}, 'rejected')" wire:confirm="Tolak pengajuan revisi ini?">Tolak</x-filament::button>
                                                    @endif
                                                </div>
                                            @endif
                                        </article>
                                    @empty
                                        <p class="text-sm text-gray-500">Belum ada pengajuan revisi. Gunakan simulasi untuk mengajukan perubahan pagu.</p>
                                    @endforelse
                                    @if($moreBudgetRevisions)
                                        <x-filament::button type="button" color="gray" wire:click="loadMoreBudgetRevisions">Tampilkan riwayat sebelumnya</x-filament::button>
                                    @endif
                                </div>
                            </details>
                            @endif
                            <details wire:ignore.self x-data x-on:rka-budget-draft-editing.window="$el.open = true; $nextTick(() => document.getElementById('budget-draft-name')?.focus())" class="rounded-lg border p-3 dark:border-gray-600">
                                <summary class="min-h-11 cursor-pointer py-2 font-medium">Siapkan draf anggaran</summary>
                                @include('filament.pages.partials.rka-budget-draft-form')
                                @if($cycleCurrent?->status === 'draft')
                                    @include('filament.pages.partials.rka-budget-import')
                                @endif
                            </details>
                            <details wire:ignore.self x-data
                                x-on:rka-sharing-revision-editing.window="$el.open = true; $nextTick(() => document.getElementById('pool-amount')?.focus())"
                                x-on:rka-sharing-pool-focused.window="$el.open = true; $nextTick(() => document.getElementById('sharing-pool-' + $event.detail.id)?.focus())"
                                id="rka-sharing-setup" tabindex="-1" class="rounded-lg border p-3 dark:border-gray-600">
                                <summary class="min-h-11 cursor-pointer py-2 font-medium">Pengaturan Sharing Budget</summary>
                                @if($cycleCurrent?->status === 'draft')
                                <form wire:submit.prevent="createPool" class="space-y-2">
                                    <h3 class="font-medium">{{ $poolRevisionId ? 'Revisi Sharing Budget: '.$poolName : 'Cost Pool dan Alokasi' }}</h3>
                                    @if($poolRevisionId)
                                        <p class="text-xs text-gray-600 dark:text-gray-300">Ubah nominal atau bobot pada penerima yang sama. Alokasi sebelumnya tetap berlaku sampai revisi disetujui.</p>
                                    @else
                                        <input wire:model="poolCode" placeholder="Kode cost pool" class="w-full border rounded-lg p-2 dark:bg-gray-900" />
                                        <input wire:model="poolName" placeholder="Nama kelompok biaya" class="w-full border rounded-lg p-2 dark:bg-gray-900" />
                                    @endif
                                    <label for="pool-amount" class="block text-sm font-medium">{{ $poolRevisionId ? 'Nominal usulan' : 'Nominal pool' }}</label>
                                    <input id="pool-amount" wire:model="poolAmount" type="number" min="0" step="0.01" placeholder="Nominal" class="w-full border rounded-lg p-2 dark:bg-gray-900" />
                                    <select aria-label="Metode alokasi" wire:model.live="poolMethod" class="w-full border rounded-lg p-2 dark:bg-gray-900">
                                        <option value="equal">Bobot sama</option>
                                        <option value="weighted">Bobot sesuai nilai yang diisi</option>
                                    </select>
                                    @if(!$poolRevisionId)
                                        <p class="text-xs text-gray-500">Masukkan bobot positif untuk unit penerima. Nilai 0/tidak diisi berarti bukan penerima.</p>
                                    @endif
                                    @foreach($units as $unit)
                                        @if(!$poolRevisionId || array_key_exists($unit->id, $poolDrivers))
                                            <div class="flex gap-2 items-center text-sm">
                                                <label for="pool-driver-{{ $unit->id }}" class="flex-1">{{ $unit->name }}</label>
                                                @if(!$poolRevisionId || $poolMethod === 'weighted')
                                                    <input id="pool-driver-{{ $unit->id }}" wire:model="poolDrivers.{{ $unit->id }}" type="number" min="0" step="0.001"
                                                        placeholder="Bobot" class="w-24 border rounded-lg p-2 dark:bg-gray-900" />
                                                @else
                                                    <span class="text-gray-500">Bobot sama</span>
                                                @endif
                                            </div>
                                        @endif
                                    @endforeach
                                    @if($poolRevisionId)
                                        <label for="pool-revision-reason" class="block text-sm font-medium">Alasan revisi Sharing Budget</label>
                                        <textarea id="pool-revision-reason" wire:model="poolRevisionReason" rows="2" maxlength="1000" class="w-full rounded-lg border p-2 dark:bg-gray-900"></textarea>
                                        <div class="flex flex-wrap gap-2">
                                            <x-filament::button type="submit" wire:loading.attr="disabled" wire:target="createPool">Ajukan revisi alokasi</x-filament::button>
                                            <x-filament::button type="button" color="gray" wire:click="resetPoolForm">Batal</x-filament::button>
                                        </div>
                                    @else
                                        <button class="px-4 py-2 bg-primary-600 text-white rounded-lg">Hitung Alokasi Draft</button>
                                    @endif
                                    @foreach($errors->getMessages() as $field => $messages)
                                        @if(str_starts_with($field, 'pool') || in_array($field, ['amount','drivers','method','impact']))
                                            @foreach($messages as $message)<p class="text-sm text-danger-600" role="alert">{{ $message }}</p>@endforeach
                                        @endif
                                    @endforeach
                                </form>
                                @endif
                                <div class="mt-4 space-y-2">
                                    <h4 class="font-medium text-sm">Cost Pool</h4>
                                    @foreach($pools as $pool)
                                        @php
                                            $revision = $pendingPoolRevisions->get($pool->id);
                                            $review = $poolRevisionReview[$pool->id] ?? null;
                                            $classification = $review['assessment'] ?? null;
                                        @endphp
                                        <article id="sharing-pool-{{ $pool->id }}" tabindex="-1" wire:key="sharing-pool-{{ $pool->id }}" class="space-y-2 rounded-lg border p-3 text-sm dark:border-gray-600">
                                            <div class="flex flex-wrap items-center justify-between gap-2">
                                                <strong>{{ $pool->name }}</strong>
                                                <x-filament::badge :color="$pool->status === 'approved' ? 'success' : 'warning'">{{ $revision ? 'Revisi menunggu keputusan' : ($pool->status === 'approved' ? 'Disetujui' : 'Draf') }}</x-filament::badge>
                                            </div>
                                            <p>Nominal: {{ \App\Support\RkaDecimal::display($pool->amount) }} · v{{ $pool->version }}</p>
                                            @if($revision)
                                                <p class="text-xs font-medium">Pagu berlaku: {{ \App\Support\RkaDecimal::display($revision->baselinePool()->amount) }} · v{{ $revision->baselinePool()->version }}</p>
                                                <p class="break-words">{{ $revision->reason }}</p>
                                                <p class="text-xs text-gray-600 dark:text-gray-300">{{ $review['message'] ?? 'Menunggu keputusan.' }}</p>
                                            @endif
                                            <div class="space-y-1 text-xs">
                                                @foreach($pool->allocations ?? [] as $unitId => $allocated)
                                                    <div class="flex justify-between gap-2">
                                                        <span>{{ $units->firstWhere('id', $unitId)?->name ?? 'Unit #'.$unitId }}</span>
                                                        <span>
                                                            @if($revision){{ \App\Support\RkaDecimal::display($revision->baselinePool()->allocations[$unitId] ?? '0.00') }} → @endif
                                                            {{ \App\Support\RkaDecimal::display($allocated) }}
                                                        </span>
                                                    </div>
                                                @endforeach
                                            </div>
                                            @if($cycleCurrent?->status === 'draft')
                                                <div class="flex flex-wrap gap-2">
                                                    @if($pool->status === 'approved' && !empty($pool->drivers))
                                                        <x-filament::button type="button" color="gray" wire:click="beginPoolRevision({{ $pool->id }})">Revisi alokasi</x-filament::button>
                                                    @elseif($pool->status === 'draft' && (int) $pool->created_by !== (int) auth()->id())
                                                        @if($revision && $isManager && $classification?->status === 'draft' && (int) $classification->prepared_by !== (int) auth()->id())
                                                            <x-filament::button type="button" wire:click="approveSharingImpact({{ $classification->id }})">Sahkan klasifikasi</x-filament::button>
                                                        @elseif(!$revision || ($review['ready'] ?? false))
                                                            <button type="button" wire:click="approvePool({{ $pool->id }}, {{ $pool->version }})" class="border rounded px-2 py-1">Setujui Alokasi</button>
                                                        @endif
                                                    @endif
                                                    @if($revision)
                                                        <x-filament::button type="button" color="gray" wire:click="withdrawPoolRevision({{ $pool->id }}, {{ $revision->id }})" wire:confirm="Hentikan revisi ini dan kembalikan alokasi sebelumnya?">{{ (int) $revision->requested_by === (int) auth()->id() ? 'Batalkan revisi' : 'Tolak revisi' }}</x-filament::button>
                                                    @endif
                                                </div>
                                            @endif
                                            @if($poolRevisionHistory->has($pool->id))
                                                <details class="text-xs">
                                                    <summary class="cursor-pointer py-1 font-medium">Riwayat revisi</summary>
                                                    @foreach($poolRevisionHistory->get($pool->id) as $past)
                                                        <div class="border-t py-2 dark:border-gray-600">
                                                            <p>v{{ $past->version }} · {{ match($past->status) {'approved' => 'Diterapkan', 'pending' => 'Menunggu', 'cancelled' => 'Dibatalkan', 'rejected' => 'Ditolak', default => $past->status} }} · {{ \App\Support\RkaDecimal::display($past->baseline['amount']) }} → {{ \App\Support\RkaDecimal::display($past->proposed['amount']) }}</p>
                                                            <p class="break-words">{{ $past->reason }}</p>
                                                            <p>Pengusul: {{ $users->firstWhere('id', $past->requested_by)?->name ?? '#'.$past->requested_by }} · {{ $past->created_at->format('d M Y H:i') }}</p>
                                                            @if($past->decided_by)<p>Keputusan: {{ $users->firstWhere('id', $past->decided_by)?->name ?? '#'.$past->decided_by }} · {{ $past->decided_at?->format('d M Y H:i') }}</p>@endif
                                                        </div>
                                                    @endforeach
                                                </details>
                                            @endif
                                        </article>
                                    @endforeach
                                </div>
                                <p class="mt-3 text-xs text-gray-500">Alokasi ini adalah rencana manajerial, bukan posting jurnal ke sistem keuangan.</p>
                            </details>
                        </div>
                    </details>
                    <details wire:ignore.self class="rounded-xl bg-white dark:bg-gray-800 shadow p-5" id="rka-journal" tabindex="-1">
                        <summary class="font-semibold cursor-pointer">Impor Jurnal XLSX (Staging)</summary>
                        <form wire:submit.prevent="importJournal" class="space-y-3 mt-4">
                            <p class="text-sm text-gray-500">File harus berisi header: line_id, journal_no, date, account_code, debit, credit; kolom opsional: unit_code, posting_status, entry_kind, related_reference. Format header dapat dipetakan melalui JSON. Data masuk staging, belum menjadi laporan realisasi final. Gunakan ekspor transaksi resmi dari sistem akuntansi, bukan rekap RKA, proyeksi, atau ringkasan perubahan anggaran. Pemeriksa mencocokkan sumber sebelum verifikasi; verifikasi sumber bukan pengesahan rekonsiliasi.</p>
                            <input wire:model="journalSource" placeholder="Identitas sistem sumber" class="w-full border rounded-lg p-2 dark:bg-gray-900" />
                            <label class="block text-xs">Mapping field ke nama header XLSX</label>
                            <textarea wire:model="journalMappingJson" rows="2" class="w-full border rounded-lg p-2 font-mono text-xs dark:bg-gray-900"></textarea>
                            <input wire:model="journalFile" type="file" accept=".xlsx" class="block w-full" />
                            <button class="px-4 py-2 bg-primary-600 text-white rounded-lg" wire:loading.attr="disabled" wire:target="journalFile,importJournal">Impor ke Staging</button>
                        </form>
                        @foreach(['journalFile','journalSource','journalMappingJson','journal'] as $field)
                            @error($field)<p role="alert" class="mt-2 text-sm text-danger-600">{{ $message }}</p>@enderror
                        @endforeach
                        <div class="mt-3">
                            @foreach($batches as $batch)
                                <div id="rka-review_journal_batch-{{ $batch->id }}" tabindex="-1" class="border-b dark:border-gray-600 py-2 text-sm flex flex-wrap items-center justify-between gap-2 focus-visible:outline-2 focus-visible:outline-primary-600">
                                    <div class="min-w-0">
                                        <p>Batch #{{ $batch->id }} · {{ $batch->source }} · {{ $batch->row_count }} baris · {{ $batch->status }}</p>
                                        @if(!empty($batch->metadata['filename']))
                                            <p class="text-xs text-gray-500 break-all">{{ $batch->metadata['filename'] }}</p>
                                        @endif
                                        @if(($batch->metadata['unbalanced_count'] ?? 0) > 0)
                                            <p class="text-xs text-amber-700 dark:text-amber-300">{{ $batch->metadata['unbalanced_count'] }} jurnal tidak seimbang dalam batch ini. Saldo akhir diperiksa pada rekonsiliasi siklus.</p>
                                        @endif
                                    </div>
                                    @if($batch->status === 'staged' && (int)$batch->imported_by !== (int)auth()->id())
                                        <button type="button" wire:click="verifyJournalBatch({{ $batch->id }})" class="border rounded px-2 py-1">Verifikasi Sumber</button>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </details>
                @endif

                @if($isFinance)
                    <details wire:ignore.self class="rounded-xl bg-white dark:bg-gray-800 shadow p-5">
                        <summary class="font-semibold cursor-pointer">Pemetaan Akun dan Klasifikasi Jurnal</summary>
                        <p class="text-xs text-gray-500 mt-2">Setiap kode akun berasal dari sumber jurnal organisasi sendiri. Mapping bersifat efektif untuk satu siklus; pembuat dan pengesah harus berbeda. Jurnal asli tidak dimodifikasi.</p>
                        @if($cycleCurrent?->status === 'draft')
                        <form wire:submit.prevent="draftJournalMapping" class="grid md:grid-cols-2 lg:grid-cols-4 gap-3 mt-4">
                            <div><label class="block text-xs mb-1">Kode sumber</label><input wire:model="mappingSource" class="w-full border rounded-lg p-2 dark:bg-gray-900" placeholder="Contoh: ledger_1" /></div>
                            <div><label class="block text-xs mb-1">Kode akun</label><input wire:model="mappingAccount" class="w-full border rounded-lg p-2 dark:bg-gray-900" /></div>
                            <div><label class="block text-xs mb-1">Perlakuan</label>
                                <select wire:model="mappingClass" class="w-full border rounded-lg p-2 dark:bg-gray-900">
                                    @foreach(['income'=>'Pendapatan eksternal','expense'=>'Beban','internal_income'=>'Pemulihan/internal income','internal_expense'=>'Beban internal','clearing'=>'Akun antara/clearing','non_pnl'=>'Neraca / bukan laba rugi'] as $key => $label)
                                        <option value="{{ $key }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div><label class="block text-xs mb-1">Kategori pendapatan akuntansi (opsional, untuk ringkasan dengan/tanpa kategori khusus)</label>
                                <input wire:model="mappingCategory" class="w-full border rounded-lg p-2 dark:bg-gray-900" placeholder="Kode kategori organisasi" />
                            </div>
                            <div><label class="block text-xs mb-1">Unit default (opsional)</label>
                                <select wire:model="mappingUnitId" class="w-full border rounded-lg p-2 dark:bg-gray-900">
                                    <option value="">Unit dari baris jurnal</option>
                                    @foreach($units as $unit)<option value="{{ $unit->id }}">{{ $unit->name }}</option>@endforeach
                                </select>
                            </div>
                            <button type="submit" class="px-4 py-2 rounded-lg bg-primary-600 text-white">Buat Draft Mapping</button>
                        </form>
                        @endif
                        <div class="overflow-x-auto mt-4">
                            <table class="w-full text-sm">
                                <thead><tr class="text-left"><th class="p-2">Sumber / akun</th><th class="p-2">Klasifikasi</th><th class="p-2">Periode</th><th class="p-2">Status</th><th class="p-2">Tindakan</th></tr></thead>
                                <tbody>
                                    @forelse($accountMappings as $mapping)
                                        <tr id="rka-review_mapping-{{ $mapping->id }}" tabindex="-1" class="border-t dark:border-gray-700 focus-visible:outline-2 focus-visible:outline-primary-600">
                                            <td class="p-2">{{ $mapping->source }} / {{ $mapping->account_code }}</td>
                                            <td class="p-2">{{ $mapping->classification }} @if($mapping->category) ({{ $mapping->category }}) @endif</td>
                                            <td class="p-2">{{ $mapping->valid_from }} – {{ $mapping->valid_to }}</td>
                                            <td class="p-2">{{ $mapping->active ? 'Disahkan' : 'Draft' }}</td>
                                            <td class="p-2">
                                                @if($cycleCurrent?->status === 'draft' && !$mapping->active && (int)$mapping->created_by !== (int)auth()->id())
                                                    <button type="button" wire:click="approveJournalMapping({{ $mapping->id }})" class="border rounded px-2 py-1">Sahkan</button>
                                                @endif
                                            </td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="5" class="p-2 text-gray-500">Belum ada mapping. Pilih akun dari file sumber sendiri.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </details>
                    <details wire:ignore.self class="rounded-xl bg-white dark:bg-gray-800 shadow p-5" id="rka-reconciliation" tabindex="-1">
                        <summary class="font-semibold cursor-pointer">Rekonsiliasi, Eliminasi Internal dan Realisasi Anggaran</summary>
                        <p class="text-xs text-gray-500 mt-2">Draf rekonsiliasi dibuat otomatis setelah perubahan data keuangan. Verifikasi wajib oleh pemeriksa independen. Laporan sementara memperlihatkan blocker tanpa menyembunyikannya. Jurnal tidak seimbang, akun belum terpetakan, clearing terbuka, dan pasangan pendapatan/beban internal yang tidak cocok menghentikan pengesahan.</p>
                        <div class="mt-4">
                            @if($cycleCurrent && $cycleCurrent->status === 'draft')
                                <button type="button" wire:click="prepareReconciliation" class="px-4 py-2 bg-primary-600 text-white rounded-lg">Hitung Ulang Manual (opsional)</button>
                            @endif
                        </div>
                        <div class="space-y-3 mt-4">
                            @forelse($reconRuns as $run)
                                <div id="rka-review_reconciliation-{{ $run->id }}" tabindex="-1" class="border dark:border-gray-700 rounded-lg p-4 focus-visible:outline-2 focus-visible:outline-primary-600">
                                    <div class="flex gap-2 flex-wrap justify-between items-center">
                                        <strong>Versi {{ $run->version }} · {{ $run->status }} · #{{ $run->id }}</strong>
                                        @if($loop->first && $cycleCurrent?->status === 'draft' && $run->status === 'draft' && (int)$run->prepared_by !== (int)auth()->id() && ($run->report_data['blocker_count'] ?? 1) === 0)
                                            <button type="button" wire:click="verifyReconciliation({{ $run->id }})" class="min-h-11 rounded-lg bg-primary-600 px-4 py-2 font-medium text-white">Sahkan Rekonsiliasi</button>
                                        @elseif(!$loop->first)
                                            <span class="text-xs text-gray-600 dark:text-gray-300">Riwayat rekonsiliasi</span>
                                        @endif
                                    </div>
                                    <p class="text-sm mt-2">Jurnal posted: {{ $run->report_data['posted_line_count'] ?? 0 }} · Blocker: <strong>{{ $run->report_data['blocker_count'] ?? '-' }}</strong></p>
                                    <p class="text-xs mt-1 text-gray-500">Pengecualian administratif: {{ $run->report_data['approved_exception_count'] ?? 0 }} · Nominal yang tidak masuk kategori anggaran: {{ $run->report_data['excluded_budget_amount'] ?? '0.00' }}</p>
                                    <div class="grid sm:grid-cols-3 gap-2 text-sm mt-3">
                                        <span>Pendapatan konsolidasi: {{ $run->report_data['consolidated']['income'] ?? '-' }}</span>
                                        <span>Beban konsolidasi: {{ $run->report_data['consolidated']['expense'] ?? '-' }}</span>
                                        <span>Surplus: {{ $run->report_data['consolidated']['surplus'] ?? '-' }}</span>
                                    </div>
                                    @if(!empty($run->report_data['blockers']))
                                        <details wire:ignore.self class="mt-3"><summary class="cursor-pointer text-sm text-red-700">Lihat masalah rekonsiliasi</summary>
                                            <div class="max-h-48 overflow-y-auto mt-2 space-y-1 text-xs">
                                                @foreach($run->report_data['blockers'] as $blocker)
                                                    <p>{{ str_replace('KPI_PROFILE', 'BUDGET_PROFILE', $blocker['code']) }} — {{ $blocker['reference'] ?? '' }}</p>
                                                @endforeach
                                            </div>
                                        </details>
                                    @endif
                                    <details wire:ignore.self class="mt-3"><summary class="cursor-pointer text-sm">Anggaran dan Realisasi per Unit (manajerial)</summary>
                                        @php $investmentSeparated = isset($run->report_data['unit_managerial'][0]['plan_investment']); @endphp
                                        @if($investmentSeparated)<p class="mt-2 text-xs text-gray-600">Beban dan surplus rencana tidak mencakup investasi. Realisasi investasi belum tersedia.</p>@endif
                                        <div class="overflow-x-auto mt-2"><table class="w-full text-xs">
                                            <thead><tr class="text-left"><th class="p-2">Unit</th><th class="p-2">Pendapatan anggaran</th><th class="p-2">Beban anggaran</th><th class="p-2">Sharing rencana</th><th class="p-2">Surplus rencana</th><th class="p-2">Surplus aktual</th>@if($investmentSeparated)<th class="p-2">Pagu investasi</th>@endif</tr></thead>
                                            <tbody>
                                                @foreach(($run->report_data['unit_managerial'] ?? []) as $entry)
                                                    <tr class="border-t"><td class="p-2">{{ $entry['unit'] }}</td>
                                                        <td class="p-2">{{ $entry['plan_income'] }}</td><td class="p-2">{{ $entry['plan_expense'] }}</td>
                                                        <td class="p-2">{{ $entry['plan_sharing'] }}</td><td class="p-2">{{ $entry['plan_surplus'] }}</td>
                                                        <td class="p-2">{{ $entry['actual_surplus'] }}</td>@if($investmentSeparated)<td class="p-2">{{ $entry['plan_investment'] }}</td>@endif</tr>
                                                @endforeach
                                            </tbody>
                                        </table></div>
                                    </details>
                                </div>
                            @empty
                                <p class="text-sm text-gray-500">Belum ada rekonsiliasi. Konfigurasikan mapping akun dan verifikasi sumber terlebih dahulu.</p>
                            @endforelse
                        </div>
                    </details>
                @endif

                @if($isFinance)
                    <details wire:ignore.self class="rounded-xl bg-white dark:bg-gray-800 shadow p-5">
                        <summary class="font-semibold cursor-pointer">Kebijakan Materialitas dan Pengecualian Terkendali</summary>
                        <p class="text-xs text-gray-500 mt-2">Pengecualian hanya boleh untuk kategori anggaran yang belum dipetakan, bukan untuk jurnal tidak seimbang, transaksi ganda, clearing terbuka, atau eliminasi internal yang bermasalah. Jumlah pengecualian dihitung bruto dan dibatasi oleh batas nominal serta persentase secara bersamaan.</p>
                        @if($isManager)
                            <form wire:submit.prevent="proposeMaterialityPolicy" class="grid md:grid-cols-3 gap-3 mt-4">
                                <div><label class="block text-xs mb-1">Batas absolut (mata uang organisasi)</label>
                                    <input wire:model="materialityAmount" type="number" min="0.01" step="0.01" class="w-full border rounded-lg p-2 dark:bg-gray-900" /></div>
                                <div><label class="block text-xs mb-1">Batas relatif (basis poin, 100 = 1%)</label>
                                    <input wire:model="materialityBasisPoints" type="number" min="1" max="10000" class="w-full border rounded-lg p-2 dark:bg-gray-900" /></div>
                                <div class="flex items-end"><button type="submit" class="px-4 py-2 bg-primary-600 text-white rounded-lg">Ajukan Kebijakan</button></div>
                            </form>
                        @endif
                        <div class="mt-3 space-y-2">
                            @foreach($materialityPolicies as $policy)
                                <div class="border-b dark:border-gray-700 py-2 flex flex-wrap justify-between text-sm gap-2">
                                    <span>v{{ $policy->version }} · batas {{ number_format($policy->absolute_minor / 100, 2) }} · {{ $policy->percentage_bps }} bps · {{ $policy->status }}</span>
                                    @if($isManager && $policy->status === 'draft' && $policy->created_by !== auth()->id())
                                        <button type="button" wire:click="activateMaterialityPolicy({{ $policy->id }})" class="border rounded px-2 py-1">Sahkan Batas</button>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                        @if($unmappedBudgetLines->count() && $cycleCurrent?->status === 'draft')
                            <form wire:submit.prevent="requestMaterialityException" class="grid md:grid-cols-3 gap-3 mt-4">
                                <div class="md:col-span-2"><label class="block text-xs mb-1">Baris anggaran yang belum masuk klasifikasi anggaran</label>
                                    <select wire:model="exceptionBudgetId" class="w-full border rounded-lg p-2 dark:bg-gray-900">
                                        <option value="">Pilih anggaran</option>
                                        @foreach($unmappedBudgetLines as $line)
                                            <option value="{{ $line->id }}">#{{ $line->id }} · {{ $line->category }} · {{ $line->name }} · {{ $line->amount }}</option>
                                        @endforeach
                                    </select></div>
                                <textarea wire:model="exceptionReason" rows="2" class="border rounded-lg p-2 dark:bg-gray-900" placeholder="Alasan dan bukti pertimbangan minimal 10 karakter"></textarea>
                                <button type="submit" class="px-4 py-2 bg-primary-600 text-white rounded-lg">Ajukan Pengecualian</button>
                            </form>
                        @endif
                        <div class="mt-3 space-y-2">
                            @foreach($materialityExceptions as $exception)
                                <div class="border-b dark:border-gray-700 py-2 flex flex-wrap gap-2 justify-between items-center text-sm">
                                    <span>#{{ $exception->id }} · Anggaran #{{ $exception->budget_line_id }} · {{ $exception->amount_minor / 100 }} · {{ $exception->status }} · {{ $exception->reason }}</span>
                                    @if($exception->status === 'requested' && $exception->requested_by !== auth()->id())
                                        <button type="button" wire:click="approveMaterialityException({{ $exception->id }})" class="border rounded px-2 py-1">Sahkan Pengecualian</button>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </details>
                @endif

                @if($isFinance && $cycleCurrent && ($cycleCurrent->settings['sharing_unit_approval_policy'] ?? '') === 'impact_based')
                    <details wire:ignore.self class="rounded-xl bg-white dark:bg-gray-800 shadow p-5">
                        <summary class="font-semibold cursor-pointer">Penilaian Dampak Sharing Budget</summary>
                        <p class="mt-2 text-xs text-gray-500">Jenis perubahan menentukan respons unit: rutin = informasi/review/persetujuan; perubahan parameter = review/persetujuan; baseline atau perpindahan tanggung jawab = persetujuan formal. Dua pengguna berbeda diperlukan untuk menetapkan penilaian. Alokasi tidak dapat disahkan bila penilaian versinya belum sah.</p>
                        @if($cycleCurrent->status === 'draft')
                            <form wire:submit.prevent="proposeSharingImpact" class="grid md:grid-cols-3 gap-3 mt-4">
                                <div><label class="block text-xs">Alokasi</label>
                                    <select wire:model="impactPoolId" class="w-full border rounded-lg p-2 dark:bg-gray-900">
                                        <option value="">Pilih pool draft</option>
                                        @foreach($pools->where('status','draft')->reject(fn ($pool) => $pendingPoolRevisions->has($pool->id)) as $pool)<option value="{{ $pool->id }}">{{ $pool->name }} · v{{ $pool->version }}</option>@endforeach
                                    </select>
                                </div>
                                <div><label class="block text-xs">Jenis perubahan</label>
                                    <select wire:model="impactChangeType" class="w-full border rounded-lg p-2 dark:bg-gray-900">
                                        <option value="baseline">Alokasi awal/baseline</option>
                                        <option value="routine">Rutin sesuai kebijakan</option>
                                        <option value="parameters">Perubahan parameter</option>
                                        <option value="transfer">Perpindahan tanggung jawab</option>
                                    </select>
                                </div>
                                <div><label class="block text-xs">Respons unit</label>
                                    <select wire:model="impactTier" class="w-full border rounded-lg p-2 dark:bg-gray-900">
                                        <option value="inform">Informasi</option>
                                        <option value="review">Review/konfirmasi</option>
                                        <option value="approve">Persetujuan formal</option>
                                    </select>
                                </div>
                                <div><label class="block text-xs">Batas review (khusus tier review)</label>
                                    <input wire:model="impactDueAt" type="datetime-local" class="w-full border rounded-lg p-2 dark:bg-gray-900" />
                                </div>
                                <div class="md:col-span-2"><label class="block text-xs">Alasan klasifikasi dampak dan dasar kebijakan</label>
                                    <textarea wire:model="impactReason" rows="2" class="w-full border rounded-lg p-2 dark:bg-gray-900" placeholder="Sebutkan dasar perubahan, besaran dampak, dan mengapa tingkat respons sesuai"></textarea>
                                </div>
                                <button type="submit" class="px-4 py-2 bg-primary-600 text-white rounded-lg">Ajukan Penilaian Dampak</button>
                            </form>
                        @endif
                        @forelse($impactAssessments as $assessment)
                            <div class="mt-3 border-b dark:border-gray-700 py-2 text-sm">
                                <div class="flex flex-wrap justify-between gap-2">
                                    <span>Pool #{{ $assessment->pool_id }} · versi {{ $assessment->pool_version }} · {{ $assessment->change_type }} / {{ $assessment->review_tier }} · {{ $assessment->status }}</span>
                                    @if($isManager && $assessment->status === 'draft' && (int) $assessment->prepared_by !== (int) auth()->id() && $cycleCurrent->status === 'draft' && !$pendingPoolRevisions->has($assessment->pool_id) && $pools->contains(fn ($pool) => (int) $pool->id === (int) $assessment->pool_id && $pool->status === 'draft' && (int) $pool->version === (int) $assessment->pool_version))
                                        <button type="button" wire:click="approveSharingImpact({{ $assessment->id }})" class="border rounded px-2 py-1">Sahkan Klasifikasi</button>
                                    @endif
                                </div>
                                <p class="text-xs text-gray-500 mt-1">{{ $assessment->reason }}</p>
                            </div>
                        @empty
                            <p class="mt-3 text-xs text-gray-500">Belum ada penilaian dampak. Alokasi belum dapat disahkan sebelum penilaian dibuat dan diverifikasi.</p>
                        @endforelse
                    </details>
                    @if($isManager)
                        <details wire:ignore.self class="rounded-xl bg-white dark:bg-gray-800 shadow p-5">
                            <summary class="font-semibold cursor-pointer">Eskalasi Review Unit yang Melewati Tenggat</summary>
                            <p class="mt-2 text-xs text-gray-500">Hanya berlaku untuk tier review yang telah melewati tenggat. Tidak ada persetujuan otomatis. Dua pejabat berbeda wajib menyetujui, dan sengketa terbuka tetap memblokir.</p>
                            @if($cycleCurrent->status === 'draft')
                                <form wire:submit.prevent="proposeSharingReviewEscalation" class="grid md:grid-cols-3 gap-3 mt-4">
                                    <select wire:model="reviewEscalationPoolId" class="border rounded-lg p-2 dark:bg-gray-900">
                                        <option value="">Pilih alokasi</option>
                                        @foreach($pools->where('status','draft') as $pool)<option value="{{ $pool->id }}">{{ $pool->name }}</option>@endforeach
                                    </select>
                                    <select wire:model="reviewEscalationUnitId" class="border rounded-lg p-2 dark:bg-gray-900">
                                        <option value="">Pilih unit belum merespons</option>
                                        @foreach($units as $unit)<option value="{{ $unit->id }}">{{ $unit->name }}</option>@endforeach
                                    </select>
                                    <textarea wire:model="reviewEscalationReason" rows="2" class="border rounded-lg p-2 dark:bg-gray-900" placeholder="Bukti upaya review dan alasan eskalasi"></textarea>
                                    <button type="submit" class="px-4 py-2 bg-primary-600 text-white rounded-lg">Ajukan Eskalasi</button>
                                </form>
                            @endif
                            @foreach($reviewEscalations as $escalation)
                                <div class="mt-3 border-b dark:border-gray-700 py-2 text-sm flex justify-between gap-2">
                                    <span>Pool #{{ $escalation->pool_id }} · Unit #{{ $escalation->unit_id }} · v{{ $escalation->pool_version }} · {{ $escalation->status }}</span>
                                    @if($escalation->status === 'pending' && $escalation->proposed_by !== auth()->id() && $cycleCurrent->status === 'draft')
                                        <button type="button" wire:click="approveSharingReviewEscalation({{ $escalation->id }})" class="border rounded px-2 py-1">Sahkan Eskalasi</button>
                                    @endif
                                </div>
                            @endforeach
                        </details>
                    @endif
                @endif

                @if($requiresUnitConsent && $unitConsentPools->count())
                    <details wire:ignore.self class="rounded-xl bg-white dark:bg-gray-800 shadow p-5" id="rka-unit-sharing" tabindex="-1">
                        <summary class="font-semibold cursor-pointer">Persetujuan Sharing Budget untuk Unit Saya</summary>
                        @error('pool') <p class="mt-2 text-sm text-danger-600" role="alert">{{ $message }}</p> @enderror
                        @error('impact') <p class="mt-2 text-sm text-danger-600" role="alert">{{ $message }}</p> @enderror
                        <p class="text-xs text-gray-500 mt-2">Penanggung jawab unit menyetujui hanya biaya yang dibebankan ke unitnya. Persetujuan berlaku untuk satu versi hasil alokasi; perubahan bobot, nominal atau penerima mengharuskan persetujuan ulang. Jika tidak sesuai, ajukan sengketa.</p>
                        <div class="mt-3 space-y-2">
                            @foreach($unitConsentPools as $pool)
                                <div class="border-b dark:border-gray-700 py-2 flex flex-wrap gap-2 items-center justify-between text-sm">
                                    @php $revision = $pendingPoolRevisions->get($pool->id); @endphp
                                    <span>{{ $pool->name }} · Versi {{ $pool->version }} · @if($revision) Berlaku {{ $revision->baselinePool()->allocations[$myUnitId] ?? '-' }} → Usulan {{ $pool->allocations[$myUnitId] ?? '-' }} @else Dibebankan {{ $pool->allocations[$myUnitId] ?? '-' }} @endif · {{ $revision ? 'Menunggu keputusan' : $pool->status }}</span>
                                    @php $assessment = $myImpactAssessmentByPool[$pool->id] ?? null; @endphp
                                    @if(($cycleCurrent->settings['sharing_unit_approval_policy'] ?? '') === 'impact_based' && (!$assessment || $assessment->status !== 'approved'))
                                        <span class="text-gray-500">Menunggu penilaian dampak independen</span>
                                    @elseif($assessment && $assessment->review_tier === 'inform')
                                        <span class="font-medium">Informasi rutin — {{ $assessment->reason }}</span>
                                    @elseif(in_array($pool->id, $signedPoolIds))
                                        <span class="font-medium text-green-700">{{ $assessment && $assessment->review_tier === 'review' ? 'Review diakui unit' : 'Disetujui unit' }}</span>
                                    @elseif($pool->status === 'draft' && $cycleCurrent?->status === 'draft' && $pool->created_by !== auth()->id())
                                        <button type="button" wire:click="consentSharedPool({{ $pool->id }}, {{ $pool->version }})" class="border rounded px-3 py-1">{{ $assessment && $assessment->review_tier === 'review' ? 'Konfirmasi Review' : 'Setujui untuk Unit Saya' }}</button>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </details>
                @endif

                @if($canRaiseDispute)
                    <details wire:ignore.self class="rounded-xl bg-white dark:bg-gray-800 shadow p-5">
                        <summary class="font-semibold cursor-pointer">Sengketa Alokasi Sharing Budget</summary>
                        <p class="text-xs text-gray-500 mt-2">Sengketa terbuka menghentikan closing sampai ada resolusi tercatat. Penanggung jawab unit hanya dapat mengajukan atas unitnya sendiri.</p>
                        @if($cycleCurrent && $cycleCurrent->status === 'draft')
                            <form wire:submit.prevent="raiseSharingDispute" class="grid md:grid-cols-3 gap-3 mt-4">
                                <select wire:model="disputePoolId" class="border rounded-lg p-2 dark:bg-gray-900">
                                    <option value="">Pilih cost pool</option>
                                    @foreach($disputePools as $pool)<option value="{{ $pool->id }}">{{ $pool->name }}</option>@endforeach
                                </select>
                                <select wire:model="disputeUnitId" class="border rounded-lg p-2 dark:bg-gray-900">
                                    <option value="">Unit terdampak</option>
                                    @foreach($units as $unit)<option value="{{ $unit->id }}">{{ $unit->name }}</option>@endforeach
                                </select>
                                <textarea wire:model="disputeReason" rows="2" class="border rounded-lg p-2 dark:bg-gray-900" placeholder="Dasar keberatan dan rujukan bukti"></textarea>
                                <button type="submit" class="px-4 py-2 bg-primary-600 text-white rounded-lg">Ajukan Sengketa</button>
                            </form>
                        @endif
                        @if($isFinance)
                            <div class="mt-3"><label class="block text-xs">Resolusi (wajib dicatat sebelum menyelesaikan sengketa)</label>
                                <textarea wire:model="disputeResolution" rows="2" class="w-full border rounded-lg p-2 dark:bg-gray-900"></textarea></div>
                        @endif
                        @foreach($sharingDisputes as $dispute)
                            <div class="border-b dark:border-gray-700 py-3 text-sm">
                                <div class="flex flex-wrap justify-between gap-3"><span>#{{ $dispute->id }} · {{ $dispute->status }} · {{ $dispute->reason }}</span>
                                    @if($isFinance && $dispute->status === 'open' && $dispute->raised_by !== auth()->id())
                                        <button type="button" wire:click="resolveSharingDispute({{ $dispute->id }})" class="border rounded px-3 py-1">Selesaikan</button>
                                    @endif
                                </div>
                                @if($dispute->resolution)<p class="mt-1 text-xs text-gray-500">Resolusi: {{ $dispute->resolution }}</p>@endif
                            </div>
                        @endforeach
                    </details>
                @endif

                @if($isManager)
                    <details wire:ignore.self class="rounded-xl bg-white dark:bg-gray-800 shadow p-5">
                        <summary class="font-semibold cursor-pointer">Kebijakan Approval Closing / Reopening</summary>
                        <p class="text-xs text-gray-500 mt-2">Konfigurasikan 2–5 tingkat persetujuan berdasarkan role organisasi. Pembuat dan pengaktif kebijakan harus berbeda; tahap approval selalu menggunakan versi policy yang dibekukan saat pengajuan.</p>
                        @if($cycleCurrent && $cycleCurrent->status === 'draft')
                            <form wire:submit.prevent="updateCycleCloseRisk" class="flex flex-wrap gap-3 items-end mt-4">
                                <div><label class="block text-xs mb-1">Risiko closing pada siklus aktif</label>
                                    <select wire:model="cycleCloseRisk" class="border rounded-lg p-2 dark:bg-gray-900">
                                        <option value="normal">Normal</option><option value="high">Tinggi</option>
                                    </select>
                                </div>
                                <button type="submit" class="px-4 py-2 border rounded-lg">Simpan Risiko Siklus</button>
                                <p class="text-xs text-gray-500">Perubahan risiko membatalkan kecocokan hash rekonsiliasi lama, jadi wajib hitung ulang.</p>
                            </form>
                        @endif
                        <form wire:submit.prevent="proposeClosingPolicy" class="grid md:grid-cols-3 gap-3 mt-4">
                            <select wire:model="policyAction" class="border rounded-lg p-2 dark:bg-gray-900">
                                <option value="cycle.close">Closing</option><option value="cycle.reopen">Pembukaan kembali</option>
                            </select>
                            <select wire:model="policyRisk" class="border rounded-lg p-2 dark:bg-gray-900">
                                <option value="normal">Normal</option><option value="high">Risiko tinggi</option>
                            </select>
                            <div class="md:col-span-3"><label class="block text-xs mb-1">Tahapan JSON (role dan label)</label>
                                <textarea wire:model="policyStepsJson" rows="3" class="w-full font-mono text-xs border rounded-lg p-2 dark:bg-gray-900" placeholder='[{"label":"Verifikasi","roles":["finance"]},{"label":"Pengesahan","roles":["owner"]}]'></textarea>
                            </div>
                            <button type="submit" class="px-4 py-2 bg-primary-600 text-white rounded-lg">Buat Draft Kebijakan</button>
                        </form>
                        @foreach($closingPolicies as $policy)
                            <div class="border-b dark:border-gray-700 py-2 text-sm flex flex-wrap justify-between gap-2">
                                <span>{{ $policy->action }} · risiko {{ $policy->conditions['risk'] ?? '-' }} · v{{ $policy->version }} · {{ $policy->active ? 'Aktif' : 'Draft/nonaktif' }}</span>
                                @if(!$policy->active && $policy->created_by !== auth()->id())
                                    <button type="button" wire:click="activateClosingPolicy({{ $policy->id }})" class="border rounded px-2 py-1">Aktifkan</button>
                                @endif
                            </div>
                        @endforeach
                    </details>
                @endif

                @if($canControlClose)
                    <details wire:ignore.self class="rounded-xl bg-white dark:bg-gray-800 shadow p-5" id="rka-closing" tabindex="-1">
                        <summary class="font-semibold cursor-pointer">Closing, Pembukaan Kembali dan Persetujuan</summary>
                        <p class="text-xs text-gray-500 mt-2">Status siklus: <strong>{{ $cycleCurrent?->status }}</strong>. Closing mewajibkan rekonsiliasi terakhir disahkan tanpa blocker, serta kebijakan approval yang aktif. Snapshot lama tidak boleh ditimpa.</p>
                        @error('closing')<p role="alert" class="mt-2 text-sm text-danger-600">{{ $message }}</p>@enderror
                        @if(($cycleCurrent?->status === 'draft' && $isFinance) || ($cycleCurrent?->status === 'closed' && $isManager))
                        <div class="mt-4 space-y-3">
                            <textarea wire:model="cycleApprovalReason" rows="2" class="w-full border rounded-lg p-2 dark:bg-gray-900" placeholder="Alasan dan dasar pengajuan minimal 10 karakter"></textarea>
                            @error('cycleApprovalReason')<p role="alert" class="text-sm text-danger-600">{{ $message }}</p>@enderror
                            @if($cycleCurrent?->status === 'draft' && $isFinance)
                                <button type="button" wire:click="submitCycleApproval('cycle.close')" class="px-4 py-2 bg-primary-600 text-white rounded-lg">Ajukan Closing Siklus</button>
                            @elseif($cycleCurrent?->status === 'closed' && $isManager)
                                <button type="button" wire:click="submitCycleApproval('cycle.reopen')" class="px-4 py-2 border rounded-lg">Ajukan Pembukaan Kembali</button>
                            @endif
                        </div>
                        @endif
                        @if($cycleApprovals->contains(fn ($approval) => $approval->can_decide ?? false))
                        <div class="mt-5">
                            <label class="block text-xs mb-1" for="rka-approval-decision-reason">Alasan penolakan persetujuan (bila diperlukan)</label>
                            <textarea id="rka-approval-decision-reason" wire:model="approvalDecisionReason" rows="2" class="w-full border rounded-lg p-2 dark:bg-gray-900"></textarea>
                            @error('approvalDecisionReason')<p role="alert" class="text-sm text-danger-600">{{ $message }}</p>@enderror
                            <p class="text-xs text-gray-500 mt-1">Jika sumber closing berubah, tolak pengajuan dengan alasan. Keuangan dapat mengajukan ulang setelah rekonsiliasi diperbaiki dan disahkan.</p>
                        </div>
                        @endif
                        <div class="space-y-3 mt-4">
                            @foreach($cycleApprovals as $approval)
                                <div id="rka-approval-{{ $approval->id }}" tabindex="-1" class="border dark:border-gray-700 rounded-lg p-3 text-sm focus-visible:outline-2 focus-visible:outline-primary-600">
                                    <div class="flex flex-wrap justify-between gap-2">
                                        <span>#{{ $approval->id }} · {{ $approval->action === 'cycle.reopen' ? 'Pembukaan kembali' : 'Closing' }} · {{ $approval->status }}@if($approval->status === 'pending') · {{ $approval->currentStepLabel() }}@endif</span>
                                        @if($approval->can_decide ?? false)
                                            <span class="flex gap-2">
                                                <button type="button" wire:click="decideCycleApproval({{ $approval->id }}, true)" class="border rounded px-3 py-1">Setujui</button>
                                                <button type="button" wire:click="decideCycleApproval({{ $approval->id }}, false)" class="border rounded px-3 py-1">Tolak</button>
                                            </span>
                                        @endif
                                    </div>
                                    <p class="text-xs mt-2 text-gray-500">{{ $approval->reason }}</p>
                                </div>
                            @endforeach
                        </div>
                        <div class="mt-4 space-y-1 text-sm">
                            @foreach($cycleClosings as $closing)
                                <div class="border-b dark:border-gray-700 py-2">
                                    <strong>Snapshot closing v{{ $closing->version }}</strong> · {{ $closing->closed_at }} · hash {{ substr($closing->report_hash, 0, 14) }}
                                </div>
                            @endforeach
                        </div>
                    </details>
                @endif

                @if($isManager || $canEditBook)
                    @if($cycleCurrent?->status === 'draft' && $canEditBook)
                        <div class="rounded-xl bg-white dark:bg-gray-800 shadow p-5 space-y-2" aria-label="Buku RKA standar">
                            <h3 class="font-semibold">Buku RKA Standar</h3>
                            <p class="text-sm text-gray-600 dark:text-gray-300">Buka draf standar siklus ini tanpa membuat template. Rekap, tabel, grafik surplus, proyeksi kas, timeline dan lampiran diambil dari data yang tersedia; narasi kebijakan tetap diperiksa manusia. Draf yang sudah ada dibuka kembali tanpa ditimpa.</p>
                            <x-filament::button type="button" wire:click="createStandardPlanningBook" wire:loading.attr="disabled" wire:target="createStandardPlanningBook">Buka atau buat draf standar</x-filament::button>
                            @error('book')<p role="alert" class="text-sm text-danger-600">{{ $message }}</p>@enderror
                        </div>
                    @endif
                    <details wire:ignore.self class="rounded-xl bg-white dark:bg-gray-800 shadow p-5" id="rka-book-template" tabindex="-1">
                        <summary class="font-semibold cursor-pointer">Template Buku RKA Dinamis</summary>
                        <div class="grid lg:grid-cols-2 gap-5 mt-4">
                            @if($isManager)
                            <form wire:submit.prevent="createTemplate" class="space-y-2">
                                <h3 class="font-medium">Template khusus (opsional)</h3>
                                <input wire:model="templateName" placeholder="Nama template" class="w-full border rounded-lg p-2 dark:bg-gray-900" />
                                <textarea wire:model="templateSections" rows="5" placeholder="Satu judul per baris. Contoh: ANGGARAN|Ringkasan Anggaran dan Realisasi" class="w-full border rounded-lg p-2 dark:bg-gray-900"></textarea>
                                <button class="px-4 py-2 bg-primary-600 text-white rounded-lg">Simpan Template</button>
                            </form>
                            @endif
                            <form wire:submit.prevent="createBook" class="space-y-2">
                                <h3 class="font-medium">Buku RKA dari Template</h3>
                                <select aria-label="Template buku" wire:model="newTemplateId" class="w-full border rounded-lg p-2 dark:bg-gray-900">
                                    <option value="">Pilih template</option>
                                    @foreach($templates as $template)
                                        <option value="{{ $template->id }}">{{ $template->name }} (v{{ $template->version }})</option>
                                    @endforeach
                                </select>
                                <label class="block text-sm">Jenis dokumen
                                    <select aria-label="Jenis dokumen" wire:model="bookKind" class="w-full rounded-lg border p-2 dark:bg-gray-900">
                                        <option value="planning">RKA perencanaan</option>
                                        <option value="closing">Laporan akhir tahun (closing)</option>
                                    </select>
                                </label>
                                <input wire:model="bookTitle" placeholder="Judul buku" class="w-full border rounded-lg p-2 dark:bg-gray-900" />
                                <button class="px-4 py-2 bg-primary-600 text-white rounded-lg">Buat Buku</button>
                            </form>
                        </div>
                    </details>
                @endif

                @if($books->count())
                    <div id="rka-book-workflow" tabindex="-1" x-data x-on:rka-book-task-focused.window="
                        const id = $event.detail.id;
                        $nextTick(() => {
                            const target = document.getElementById(id);
                            if (target) { target.focus({ preventScroll: true }); target.scrollIntoView({ block: 'center' }); }
                        });
                    " class="grid min-w-0 grid-cols-1 lg:grid-cols-3 gap-5">
                        <div class="rounded-xl bg-white dark:bg-gray-800 shadow p-5">
                            <h3 class="font-semibold">Buku RKA</h3>
                            @foreach($books as $book)
                                <button wire:click="selectBook({{ $book->id }})"
                                    class="w-full text-left border dark:border-gray-600 rounded-lg p-3 mt-2 text-sm {{ $bookId === $book->id ? 'border-primary-500' : '' }}">
                                    {{ $book->title }} · {{ $book->kind === 'planning' ? 'Perencanaan' : 'Laporan akhir tahun' }} · {{ $book->status === 'published' ? 'Terbit' : 'Draf' }}@if($book->status === 'published' && $book->kind === 'planning' && !empty($book->snapshot['planning_version'])) · v{{ $book->snapshot['planning_version'] }}@endif
                                </button>
                            @endforeach
                        </div>
                        <div class="min-w-0 lg:col-span-2 rounded-xl bg-white dark:bg-gray-800 shadow p-5">
                            @if($bookId)
                                @php
                                    $selectedBook = $books->firstWhere('id', $bookId);
                                    $planHash = $planningBookPreview['planning_source_hash'] ?? '';
                                    $isPlan = $selectedBook?->kind === 'planning';
                                @endphp
                                <h3 class="font-semibold">Editor dan Review Buku</h3>
                                @if($isPlan && $selectedBook->status === 'draft')
                                    @if($planningBookError)
                                        <p class="mt-2 text-sm text-amber-700 dark:text-amber-300">{{ $planningBookError }}</p>
                                    @elseif($planningBookPreview)
                                        @include('filament.pages.partials.rka-planning-book-preview')
                                    @endif
                                @endif
                                <div class="space-y-2 mt-3">
                                    @foreach($bookSections as $section)
                                        <div id="rka-book-section-{{ $section->id }}" tabindex="-1" wire:key="book-section-{{ $section->id }}"
                                            class="flex flex-wrap items-center justify-between gap-2 border-b dark:border-gray-600 py-2 text-sm {{ $sectionId === $section->id ? 'bg-gray-50 dark:bg-gray-900' : '' }}">
                                            <button wire:click="selectSection({{ $section->id }})" class="text-left underline">{{ $section->title }}</button>
                                            @php
                                                $stalePlanSection = $isPlan && $section->status === 'approved' &&
                                                    (!$planHash || ($section->source_references['planning_source_hash'] ?? '') !== $planHash) &&
                                                    $selectedBook?->status === 'draft';
                                            @endphp
                                            <span>{{ $stalePlanSection ? 'Tinjau ulang' : $section->status }}</span>
                                            @if($selectedBook?->status === 'draft' && $canApproveBookSection &&
                                                ($section->status === 'review' || $stalePlanSection) && (int)$section->last_edited_by !== (int)auth()->id() &&
                                                (!$isPlan || $planHash))
                                                <button wire:click="approveSection({{ $section->id }}{{ $isPlan ? ', \''.\App\Services\RkaPlatform\BookPublishingService::reviewFingerprint($section, $planHash).'\'' : '' }})" class="px-2 py-1 border rounded">{{ $stalePlanSection ? 'Setujui ulang' : 'Setujui' }}</button>
                                            @endif
                                        </div>
                                    @endforeach
                                </div>
                                @if($sectionId)
                                    @php $selectedSection = $bookSections->firstWhere('id', $sectionId); @endphp
                                    @if($canEditBook && $selectedBook?->status === 'draft' && $selectedSection &&
                                        ($selectedSection->block_type ?? 'narrative') === 'narrative' &&
                                        ($isPlan || $selectedSection->status !== 'approved'))
                                    <form wire:submit.prevent="saveSection" class="mt-4 space-y-2">
                                        <label class="font-medium text-sm">Isi bagian terpilih</label>
                                        <textarea wire:model="sectionContent" rows="7" class="w-full border rounded-lg p-2 dark:bg-gray-900" placeholder="Narasi bagian buku"></textarea>
                                        <button class="px-4 py-2 bg-primary-600 text-white rounded-lg">Ajukan Review Bagian</button>
                                    </form>
                                    @elseif($selectedSection && ($selectedSection->block_type ?? 'narrative') !== 'narrative')
                                        @php $automaticSource = $selectedBook->status === 'published' ? $selectedBook->snapshot : $planningBookPreview; @endphp
                                        @if($automaticSource)
                                            <div class="mt-3 min-w-0 max-w-full space-y-2" aria-label="Isi bagian otomatis">
                                                @foreach(app(\App\Services\RkaPlatform\BookAutoContentService::class)->printTables($selectedSection->block_type, $automaticSource) as $table)
                                                    @if(!empty($table['detail_history']))
                                                        <details wire:ignore.self class="rounded-lg border border-gray-200 p-3 dark:border-gray-700" wire:key="history-{{ $bookId }}-{{ $table['sheet'] }}">
                                                            <summary class="cursor-pointer text-sm font-medium">{{ $table['title'] }} <span class="font-normal text-gray-500">({{ count($table['rows']) }} baris)</span></summary>
                                                    @elseif(isset($table['title']))<h4 class="text-sm font-medium">{{ $table['title'] }}</h4>@endif
                                                    <div class="min-w-0 max-w-full overflow-x-auto">
                                                        <table class="w-full text-sm">
                                                            <thead><tr>@foreach($table['headers'] as $header)<th class="p-1 text-left">{{ $header }}</th>@endforeach</tr></thead>
                                                            <tbody>@foreach($table['rows'] as $rowIndex => $row)<tr class="border-t dark:border-gray-600 {{ in_array($rowIndex,$table['subtotal_rows'] ?? [],true) ? 'font-semibold bg-gray-50 dark:bg-gray-800' : '' }}">
                                                                @foreach($row as $i => $value)
                                                                    @php $scale = $table['decimal_columns'][$i] ?? (in_array($i, $table['money_columns'] ?? [], true) ? 2 : null); @endphp
                                                                    <td class="p-1 {{ $scale !== null ? 'text-right whitespace-nowrap' : 'break-words' }}">{{ $scale !== null ? (\App\Support\RkaDecimal::display($value, $scale) ?: ($value === '' ? '—' : '0,00')) : $value }}</td>
                                                                @endforeach
                                                            </tr>@endforeach</tbody>
                                                        </table>
                                                    </div>
                                                    @if(!empty($table['detail_history']))</details>@endif
                                                @endforeach
                                                @if(in_array($selectedSection->block_type,['unit_budget','unit_kpi'],true))
                                                    @include('filament.pages.partials.rka-book-verified-narratives')
                                                @endif
                                            </div>
                                        @else
                                            <p class="mt-3 text-sm text-gray-500">Tabel otomatis tersedia setelah sumber data siap.</p>
                                        @endif
                                    @else
                                        <div class="mt-3 whitespace-pre-wrap text-sm">{{ $sectionContent }}</div>
                                    @endif
                                @endif
                                @php $selectedBook = $books->firstWhere('id', $bookId); @endphp
                                @if($selectedBook && $selectedBook->status === 'published')
                                    @if($canEditBook || $canPublishBook)
                                    <div class="flex flex-wrap gap-3 mt-4">
                                        @foreach(['docx','pdf','xlsx'] as $format)
                                            <a class="underline text-primary-600" href="{{ route('rka-platform.books.download', ['book' => $bookId, 'format' => $format]) }}">Unduh {{ strtoupper($format) }}</a>
                                        @endforeach
                                    </div>
                                    @endif
                                @elseif($selectedBook)
                                    @if($isPlan && ($canEditBook || $canPublishBook))
                                        <p class="mt-3 text-sm">Unduhan draf mencakup anggaran tersimpan, termasuk rincian belum disetujui. Bukan dokumen resmi.</p>
                                        <div class="flex flex-wrap gap-3 mt-2">
                                            @foreach(['docx','pdf','xlsx'] as $format)
                                                <a class="underline text-primary-600" href="{{ route('rka-platform.books.download', ['book'=>$bookId,'format'=>$format,'preview'=>1]) }}">Unduh draf {{ strtoupper($format) }}</a>
                                            @endforeach
                                        </div>
                                    @endif
                                    @if(!config('rka_platform.enable_official_publication', false))
                                        <p class="mt-4 text-xs text-amber-700">Penerbitan resmi belum diaktifkan oleh pengelola sistem.</p>
                                    @elseif($canPublishBook)
                                        @if(!$isPlan || \App\Services\RkaPlatform\BookPublishingService::planningReady($selectedBook,$bookSections,$planHash,(int)auth()->id()))
                                            <button id="rka-book-publication" wire:click="publishBook({{ $isPlan ? '\''.\App\Services\RkaPlatform\BookPublishingService::publicationFingerprint($selectedBook, $bookSections, $planHash).'\'' : '' }})"
                                                wire:confirm="Terbitkan snapshot resmi? Dokumen yang sudah terbit tidak dapat ditimpa."
                                                class="mt-4 px-4 py-2 bg-primary-600 text-white rounded-lg">{{ $isPlan ? 'Terbitkan RKA Perencanaan' : 'Validasi dan Terbitkan Snapshot' }}</button>
                                        @elseif($isPlan)
                                            <p class="mt-4 text-sm">{{ $bookSections->contains(fn ($s) => (int)$s->last_edited_by === (int)auth()->id()) ? 'Penerbit harus independen dari penulis terakhir bagian buku.' : 'Lengkapi narasi wajib dan selesaikan review bagian pada versi data anggaran saat ini.' }}</p>
                                        @endif
                                    @endif
                                @endif
                            @else
                                <p class="text-sm text-gray-500">Pilih buku untuk mulai menyusun dan mereview isi.</p>
                            @endif
                        </div>
                    </div>
                @endif
            @endif
        @endif
        @if($errors->any())
            <div class="rounded-lg border border-red-400 p-4 text-sm text-red-700 dark:text-red-300">
                <strong>Periksa isian:</strong>
                <ul class="list-disc ml-5">
                    @foreach($errors->getMessages() as $field => $messages)
                        @if($field === 'budgetFile' && count($messages) > 1)
                            <li>{{ count($messages) }} baris impor perlu diperbaiki. Lihat daftar di bagian Impor anggaran dari Excel.</li>
                        @else
                            @foreach($messages as $error)<li>{{ $error }}</li>@endforeach
                        @endif
                    @endforeach
                </ul>
            </div>
        @endif
    </div>
</x-filament-panels::page>
