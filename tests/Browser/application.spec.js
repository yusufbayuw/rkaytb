import { test, expect } from '@playwright/test';
import fs from 'node:fs';
import { execFileSync } from 'node:child_process';

const password = 'Browser-test-password-2026!';
const routes = () => JSON.parse(fs.readFileSync('.tools/browser-fixtures.json', 'utf8')).resources;

async function submitLogin(page, email, secret) {
    await page.goto('/admin/login');
    await expect(page.locator('input[type=email]')).toBeVisible();
    // A rendered form can precede Livewire's input listeners.
    await page.waitForFunction(() => Boolean(window.Livewire?.all().length));
    await page.locator('input[type=email]').fill(email);
    await page.locator('input[type=password]').fill(secret);
    await page.getByRole('button', { name: 'Masuk', exact: true }).click();
}

async function login(page, email = 'admin@example.test') {
    await submitLogin(page, email, password);
    await expect(page).toHaveURL(/\/admin$/, { timeout: 45000 });
    await expect(page.locator('h1').first()).toBeVisible();
}

async function switchUser(page, email) {
    // Real logout invalidates the server session. Clearing cookies alone races
    // with late Livewire responses that can restore the previous session cookie.
    await page.goto('/admin');
    await page.locator('.fi-account-widget-logout-form button[type=submit]:visible').click();
    await expect(page).toHaveURL(/\/admin\/login$/);
    await login(page, email);
}

async function rkaCategory(page, name = 'Investasi') {
    await page.goto(routes().RkaResource);
    await categoryFilter(page, name);
}

async function categoryFilter(page, name) {
    const filters = page.locator('.fi-tabs').first();
    const button = filters.getByRole('button', { name, exact: true });
    if (await button.isVisible()) await button.click();
    else {
        await filters.locator('[data-tabs-overflow-ellipsis]:visible').click();
        await page.getByRole('menuitem', { name, exact: true }).click();
    }
}

let browserClientOrdinal = 0;
test.beforeEach(async ({ page }, info) => {
    // Each independent browser fixture gets its own test-router loopback identity.
    // Multiple logins inside one scenario still share its real limiter bucket.
    const ordinal = ++browserClientOrdinal;
    if (info.workerIndex > 255 || ordinal > 255) throw new Error('Browser fixture address space exhausted.');
    await page.context().setExtraHTTPHeaders({ 'X-RKA-Browser-Client': `127.42.${info.workerIndex}.${ordinal}` });
    page._applicationErrors = [];
    page.on('pageerror', error => page._applicationErrors.push(error.message));
    page.on('response', response => {
        if (response.url().startsWith('http://127.0.0.1:8771') && response.status() >= 500) {
            page._applicationErrors.push(`${response.status()} ${response.url()}`);
        }
    });
});

test.afterEach(async ({ page }) => {
    expect(page._applicationErrors).toEqual([]);
});

test('all resources, dashboard, and profile load with working Livewire and both themes', async ({ page }, info) => {
    test.setTimeout(120000);
    await login(page);
    await page.emulateMedia({ colorScheme: 'dark' });
    await expect(page.locator('html')).toHaveClass(/dark/);
    await page.screenshot({ path: info.outputPath('dashboard-dark.png'), fullPage: true });
    await page.emulateMedia({ colorScheme: 'light' });
    await expect(page.locator('html')).not.toHaveClass(/dark/);
    for (const url of Object.values(routes())) {
        const response = await page.goto(url);
        expect(response.status(), url).toBe(200);
        await expect(page.locator('h1').first()).toBeVisible();
        await page.waitForFunction(() => Boolean(window.Livewire?.all().length));
    }
    await page.goto('/admin/profile');
    await page.getByLabel('Nama', { exact: true }).fill(`Administrator Browser ${info.project.name}`);
    await page.getByRole('button', { name: 'Simpan Profil', exact: true }).click();
    await expect(page.getByText('Profil berhasil diperbarui.', { exact: true })).toBeVisible();
    await page.reload();
    await expect(page.getByLabel('Nama', { exact: true })).toHaveValue(`Administrator Browser ${info.project.name}`);
    await page.screenshot({ path: info.outputPath('profile-light.png'), fullPage: true });
});

test('legacy Detail XLSX template upload and explicit confirmations', async ({ page }, info) => {
    test.setTimeout(120000);
    await login(page);
    const unit = 'Legacy Detail QA ' + info.project.name + '-' + info.retry;
    await page.goto(routes().UnitResource);
    await page.getByRole('button', { name: /^(Buat|Create) Unit$/i }).click();
    const dialog = page.locator('[role="dialog"][aria-modal="true"].fi-modal-open');
    await dialog.getByRole('textbox', { name: /^Nama/ }).fill(unit);
    await dialog.getByRole('button', { name: /^(Buat|Create)$/ }).click();
    await expect(page.getByRole('row').filter({ hasText: unit })).toBeVisible();
    await page.goto(routes().RkaResource);
    await page.waitForFunction(() => Boolean(window.Livewire?.all().length));
    await page.getByRole('link', { name: 'Impor Detail XLSX', exact: true }).click();
    await expect(page.getByRole('heading', { name: 'Impor RKA Lama dari Excel', exact: true })).toBeVisible();
    await page.waitForFunction(() => Boolean(window.Livewire?.all().length));
    const templatePromise=page.waitForEvent('download');
    await page.getByRole('button', { name: 'Unduh template Detail', exact: true }).click();
    const template=await templatePromise;
    expect(template.suggestedFilename()).toBe('template-rka-detail.xlsx');
    await template.saveAs(info.outputPath('template-detail.xlsx'));
    const file=info.outputPath('detail.xlsx');
    execFileSync(process.env.PHP_BINARY || 'php', ['-r',
        'require "vendor/autoload.php"; $w=new PhpOffice\\PhpSpreadsheet\\Spreadsheet(); $s=$w->getActiveSheet()->setTitle("Detail"); $s->fromArray([["root","child","  ","URAIAN",1,2,3,4,5,6,7,8,9,10,11,12],[1,0,null,"QA Root"],[2,1,null,"Maintenance"],[3,2,"Akun Uji","QA Mixed",10.125],[4,3,"Akun Uji","QA Child",5],[5,1,null,"Gaji"],[6,5,null,"QA Salary",20]]); $s->setCellValueExplicit("C7",$argv[2],PhpOffice\\PhpSpreadsheet\\Cell\\DataType::TYPE_STRING); (new PhpOffice\\PhpSpreadsheet\\Writer\\Xlsx($w))->save($argv[1]); $w->disconnectWorksheets();',
        file,'QA-LEGACY-'+info.project.name+'-'+info.retry]);
    await page.getByRole('combobox', { name: 'Unit tujuan', exact: true }).selectOption({label:unit});
    await expect(page.getByLabel('File Detail XLSX', {exact:true})).toBeEnabled();
    await page.getByLabel('File Detail XLSX', {exact:true}).setInputFiles(file);
    await page.getByRole('button', { name: 'Periksa pratinjau', exact: true }).click();
    await expect(page.getByText('QA Root · 6 baris sumber',{exact:true})).toBeVisible();
    await expect(page.getByText('Total Rp 35,13',{exact:true})).toBeVisible();
    await page.getByRole('combobox',{name:'Kategori tujuan 2',exact:true}).selectOption({label:'Maintenance'});
    await page.getByRole('combobox',{name:'Kategori tujuan 5',exact:true}).selectOption({label:'Gaji'});
    const submit=page.getByRole('button',{name:'Impor ke RKA Lama',exact:true});
    await expect(submit).toBeDisabled();
    await page.getByLabel(/Nominal tersebut merupakan anggaran tambahan/).check();
    await page.getByLabel(/Saya menyetujui pembulatan/).check();
    await page.getByLabel(/Tambahkan hanya kode akun/).check();
    await expect(submit).toBeEnabled();
    await page.screenshot({path:info.outputPath('legacy-detail-preview.png')});
    page.once('dialog',dialog=>dialog.accept());
    await submit.click();
    await expect(page).toHaveURL(routes().RkaResource);
    await expect(page.getByText('6 baris RKA dibuat.',{exact:true})).toBeVisible();
    // Verify persisted import, not just the preview or successful transport request.
    await page.reload();
    await categoryFilter(page,'Maintenance');
    await expect(page.getByText('QA Mixed', { exact: true }).first()).toBeVisible();
});

test('unified budget views edit monthly amounts paste Detail XLSX and export', async ({ page }, info) => {
    test.setTimeout(180000);
    await login(page, 'grid-maker@example.test');
    await page.goto('/admin/rka-budget');
    await page.waitForFunction(() => Boolean(window.Livewire?.all().length));
    const cycle = page.getByRole('combobox', { name: 'Siklus RKA', exact: true });
    const name = 'Tabel ' + info.project.name + '-' + info.retry;
    const year = 2050 + (info.project.name === 'mobile' ? 2 : 0) + info.retry;
    await cycle.selectOption({ label: name + ' — ' + year });
    await expect(page.getByRole('table', { name: 'Tabel anggaran bulanan' })).toBeVisible();
    const row = page.getByRole('row').filter({ has: page.getByText('Internet contoh', { exact: true }) });
    await expect(row).toContainText('30,00');
    await row.getByRole('button', { name: 'Edit bulan', exact: true }).click();
    await page.getByLabel('Tempel sel bulan', { exact: true }).fill(['12.25','21.75',...Array(10).fill('0')].join('\t'));
    await page.getByRole('button', { name: 'Terapkan ke sel', exact: true }).click();
    await expect(page.getByText('Total baru: 34,00', { exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Simpan bulan', exact: true }).click();
    await expect(row).toContainText('34,00');
    const tabs = page.getByRole('navigation', { name: 'Kategori anggaran', exact: true });
    await tabs.getByRole('button', { name: 'COST', exact: true }).click();
    await expect(tabs.getByRole('button', { name: 'COST', exact: true })).toHaveAttribute('aria-current','true');
    const table = page.getByRole('table', { name: 'Tabel anggaran bulanan' });
    await expect(table.getByRole('columnheader',{name:'Harga satuan',exact:true})).toBeVisible();
    const basis = page.getByRole('button',{name:'Volume & harga',exact:true});
    await basis.click();
    await expect(basis).toHaveAttribute('aria-pressed','false');
    await expect(table.getByRole('columnheader',{name:'Harga satuan',exact:true})).toHaveCount(0);
    await row.getByRole('button',{name:'Edit baris',exact:true}).click();
    await expect(table.getByRole('columnheader',{name:'Harga satuan',exact:true})).toBeVisible();
    const editRow=table.getByRole('row').filter({has:page.getByRole('textbox',{name:'Uraian baris',exact:true})});
    await editRow.getByRole('textbox',{name:'Uraian baris',exact:true}).fill('Internet contoh baru');
    await editRow.getByRole('combobox',{name:'Cara menghitung baris',exact:true}).selectOption('quantity_price');
    await expect(editRow.getByRole('textbox',{name:'Volume baris',exact:true})).toBeVisible();
    await editRow.getByRole('textbox',{name:'Volume baris',exact:true}).fill('4');
    await editRow.getByRole('textbox',{name:'Harga satuan baris',exact:true}).fill('8.50');
    await editRow.getByRole('textbox',{name:'Satuan baris',exact:true}).fill('paket');
    await page.getByRole('button',{name:'Simpan baris',exact:true}).click();
    const updated = table.getByRole('row').filter({has:page.getByText('Internet contoh baru',{exact:true})});
    await expect(updated).toContainText('34,00');
    await expect(table.getByRole('columnheader',{name:'Harga satuan',exact:true})).toHaveCount(0);
    await basis.click();
    await expect(table.getByRole('columnheader',{name:'Harga satuan',exact:true})).toBeVisible();
    await expect(updated).toContainText('paket');
    await table.getByRole('button',{name:'Tambah anak Layanan IT',exact:true}).click();
    await expect(page.getByText('Kelompok tujuan: Layanan IT',{exact:true})).toBeVisible();
    page.once('dialog', dialog=>dialog.accept());
    await page.getByRole('button',{name:'Tutup formulir',exact:true}).click();
    await expect(page.getByText('Kelompok tujuan: Layanan IT',{exact:true})).toHaveCount(0);
    await page.reload();
    await expect(tabs.getByRole('button',{name:'COST',exact:true})).toHaveAttribute('aria-current','true');
    await expect(updated).toContainText('paket');
    await tabs.getByRole('button',{name:'Semua kategori',exact:true}).click();
    await expect(tabs.getByRole('button',{name:'Semua kategori',exact:true})).toHaveAttribute('aria-current','true');
    await page.getByRole('button', { name: 'Rincian', exact: true }).click();
    await expect(page.locator('[aria-label="Tabel rincian anggaran"] .fi-ta-table')).toBeVisible();
    await page.getByRole('button', { name: 'Ringkasan', exact: true }).click();
    await expect(page.getByRole('table', { name: 'Ringkasan anggaran' })).toContainText('34,00');
    await page.reload();
    await expect(page.getByRole('button', { name: 'Ringkasan', exact: true })).toHaveAttribute('aria-pressed','true');
    await page.getByRole('button', { name: 'Bulanan', exact: true }).click();
    const widths = await page.evaluate(() => ({ viewport: document.documentElement.clientWidth, page: document.documentElement.scrollWidth }));
    expect(widths.page).toBeLessThanOrEqual(widths.viewport + 1);
    await page.screenshot({ path: info.outputPath('anggaran-bulanan.png'), fullPage: true });
    await page.getByRole('button', { name: 'Impor XLSX', exact: true }).click();
    await page.getByRole('combobox', { name: 'Format Excel', exact: true }).selectOption('detail');
    const file = info.outputPath('detail.xlsx');
    execFileSync(process.env.PHP_BINARY || 'php', ['-r',
        'require "vendor/autoload.php"; $w=new PhpOffice\\PhpSpreadsheet\\Spreadsheet(); $s=$w->getActiveSheet()->setTitle("Detail"); $s->fromArray([["root","child"," ","URAIAN",1,2,3,4,5,6,7,8,9,10,11,12],[1,0,null,"QA Root"],[2,1,null,"CAPEX"],[3,2,"0042","Induk langsung QA",10],[4,3,"0042","Anak QA",5]]); $s->setCellValueExplicit("C4","0042",PhpOffice\\PhpSpreadsheet\\Cell\\DataType::TYPE_STRING); $s->setCellValueExplicit("C5","0042",PhpOffice\\PhpSpreadsheet\\Cell\\DataType::TYPE_STRING); (new PhpOffice\\PhpSpreadsheet\\Writer\\Xlsx($w))->save($argv[1]); $w->disconnectWorksheets();',
        file]);
    await page.getByLabel('File anggaran (XLSX, maksimal 5 MB)', { exact: true }).setInputFiles(file);
    await page.getByRole('button', { name: 'Baca kelompok Detail', exact: true }).click();
    await expect(page.getByText('QA Root · 2 rincian', { exact: true })).toBeVisible();
    await expect(page.getByText('Baris 4 · Induk langsung QA · 10,00', { exact: true })).toBeVisible();
    await page.getByLabel(/Nominal tersebut merupakan anggaran tambahan/).check();
    await page.getByRole('button', { name: 'Periksa pratinjau', exact: true }).click();
    await expect(page.getByText('2 rincian untuk Unit Tabel Uji', { exact: true })).toBeVisible();
    page.once('dialog', dialog => dialog.accept());
    await page.getByRole('button', { name: 'Impor sebagai draf', exact: true }).click();
    await expect(page.getByText('3 rincian sesuai filter', { exact: false })).toBeVisible();
    page.once('dialog',dialog=>dialog.accept());
    await page.getByRole('button',{name:'Tutup formulir',exact:true}).click();
    await expect(table.getByRole('checkbox',{name:'Pilih draf Anak QA',exact:true})).toBeVisible();
    await table.getByRole('checkbox',{name:'Pilih draf Anak QA',exact:true}).check();
    await table.getByRole('checkbox',{name:'Pilih draf Induk langsung QA (Anggaran langsung)',exact:true}).check();
    await page.getByRole('button',{name:'Edit beberapa baris',exact:true}).click();
    const batch=page.getByRole('table',{name:'Tabel edit beberapa baris',exact:true});
    await expect(batch.getByRole('textbox',{name:'Uraian baris 1',exact:true})).toHaveValue('Induk langsung QA (Anggaran langsung)');
    await expect(batch.getByRole('textbox',{name:'Uraian baris 2',exact:true})).toHaveValue('Anak QA');
    await page.getByText('Tempel blok bulan dari Excel',{exact:true}).click();
    await page.getByRole('textbox',{name:'Tempel blok bulan Excel',exact:true}).fill([
        ['12',...Array(11).fill('0')].join('\t'), ['7.50',...Array(11).fill('0')].join('\t')
    ].join('\n'));
    await page.getByRole('button',{name:'Terapkan blok',exact:true}).click();
    await expect(batch.getByRole('textbox',{name:'Baris 2 Jan '+year,exact:true})).toHaveValue('7.50');
    await batch.getByRole('textbox',{name:'Uraian baris 2',exact:true}).fill('Anak QA hasil edit');
    await page.screenshot({path:info.outputPath('anggaran-edit-batch.png'),fullPage:true});
    await page.getByRole('button',{name:'Simpan semua baris',exact:true}).click();
    await expect(batch).toHaveCount(0);
    await expect(table.getByRole('row').filter({has:page.getByText('Anak QA hasil edit',{exact:true})})).toContainText('7,50');
    await page.reload();
    await expect(table.getByRole('row').filter({has:page.getByText('Anak QA hasil edit',{exact:true})})).toContainText('7,50');
    const downloadPromise = page.waitForEvent('download');
    await page.getByRole('button', { name: 'Ekspor Detail', exact: true }).click();
    const download = await downloadPromise;
    expect(download.suggestedFilename()).toMatch(/^detail-\d+-unit-\d+\.xlsx$/);
    await download.saveAs(info.outputPath('detail-export.xlsx'));
    await switchUser(page,'grid-reviewer@example.test');
    await page.goto('/admin/rka-budget');
    await page.getByRole('combobox',{name:'Siklus RKA',exact:true}).selectOption({label:name+' — '+year});
    await page.getByRole('button',{name:'Tinjau draf',exact:true}).click();
    const reviewTable=page.locator('[aria-label="Tabel rincian anggaran"] .fi-ta-table');
    await expect(reviewTable).toBeVisible();
    await expect(reviewTable.getByText('Anak QA hasil edit',{exact:true})).toBeVisible();
    await expect(reviewTable.getByText('Draf pemeriksa sendiri',{exact:true})).toHaveCount(0);
    await expect(reviewTable.getByText('Koreksi rincian',{exact:true})).toHaveCount(0);
    await expect(page.getByRole('button',{name:'Tambah rincian',exact:true})).toHaveCount(0);
    await page.getByRole('button',{name:'Susun anggaran',exact:true}).click();
    await expect(table.getByText('Draf pemeriksa sendiri',{exact:true})).toBeVisible();
});

test('spreadsheet keyboard paste undo create and copy groups', async ({ page }, info) => {
    test.setTimeout(180000);
    await login(page,'grid-maker@example.test');
    await page.goto('/admin/rka-budget');
    await page.waitForFunction(()=>Boolean(window.Livewire?.all().length));
    const year=2060+(info.project.name==='mobile'?2:0)+info.retry;
    await page.getByRole('combobox',{name:'Siklus RKA',exact:true}).selectOption({label:'Spreadsheet '+info.project.name+'-'+info.retry+' — '+year});
    const grid=page.getByRole('table',{name:'Tabel anggaran bulanan',exact:true});
    const fold=grid.getByRole('button',{name:'Lipat atau buka Sheet Operasional',exact:true});
    await expect(grid.getByText('Sheet Internet',{exact:true})).toBeVisible();
    await fold.click();
    await expect(grid.getByText('Sheet Internet',{exact:true})).toBeHidden();
    await expect(fold).toHaveAttribute('aria-expanded','false');
    await fold.click();
    await expect(grid.getByText('Sheet Internet',{exact:true})).toBeVisible();
    const tabs=page.getByRole('navigation',{name:'Kategori anggaran',exact:true});
    await tabs.getByRole('button',{name:'COST',exact:true}).click();
    await expect(tabs.getByRole('button',{name:'COST',exact:true})).toHaveAttribute('aria-current','true');
    await page.getByRole('combobox',{name:'Baris per halaman',exact:true}).selectOption('100');
    await expect(page.getByRole('combobox',{name:'Baris per halaman',exact:true})).toHaveValue('100');
    await page.getByRole('button',{name:'Edit anggaran',exact:true}).click();
    const sheet=page.getByRole('table',{name:'Tabel edit beberapa baris',exact:true});
    await expect(sheet).toBeVisible();
    const name1=sheet.getByRole('textbox',{name:'Uraian baris 1',exact:true});
    const name2=sheet.getByRole('textbox',{name:'Uraian baris 2',exact:true});
    const code1=sheet.getByRole('textbox',{name:'Kode akun baris 1',exact:true});
    const code2=sheet.getByRole('textbox',{name:'Kode akun baris 2',exact:true});
    await expect(name1).toHaveValue('Sheet Internet');
    await name1.focus();
    await name1.press('Enter');
    await expect(name2).toBeFocused();
    await name2.press('ArrowUp');
    await expect(name1).toBeFocused();
    await name1.press('Tab');
    await expect(code1).toBeFocused();
    async function paste(cell,text) {
        await cell.focus();
        await cell.evaluate((el,value)=>{
            const data=new DataTransfer();
            data.setData('text/plain',value);
            el.dispatchEvent(new ClipboardEvent('paste',{clipboardData:data,bubbles:true,cancelable:true}));
        },text);
    }
    await paste(name1,'Internet spreadsheet\t0001\nATK spreadsheet\t0002');
    await expect(name1).toHaveValue('Internet spreadsheet');
    await expect(code2).toHaveValue('0002');
    await page.getByRole('button',{name:'Undo',exact:true}).click();
    await expect(name1).toHaveValue('Sheet Internet');
    await expect(code2).toHaveValue('0042');
    await page.getByRole('button',{name:'Redo',exact:true}).click();
    await expect(name2).toHaveValue('ATK spreadsheet');
    const jan1=sheet.getByRole('textbox',{name:'Baris 1 Jan '+year,exact:true});
    const feb1=sheet.getByRole('textbox',{name:'Baris 1 Feb '+year,exact:true});
    const jan2=sheet.getByRole('textbox',{name:'Baris 2 Jan '+year,exact:true});
    await paste(jan1,'4\t3\n5\t6');
    await expect(jan1).toHaveValue('4');
    await expect(feb1).toHaveValue('3');
    await expect(jan2).toHaveValue('5');
    await expect(sheet.locator('[aria-label="Jumlah bulan baris 1"]')).toHaveText('7,00');
    await paste(sheet.getByRole('textbox',{name:'Baris 2 Des '+year,exact:true}),'1\t2\n3\t4');
    await expect(page.getByRole('status').filter({hasText:'Tidak ada sel diubah'})).toBeVisible();
    await expect(jan2).toHaveValue('5');
    await expect(sheet.getByLabel('Total baris 1',{exact:true})).toHaveText('7,00');
    const guarded=await page.evaluate(()=>{
        const e=new Event('beforeunload',{cancelable:true});
        window.dispatchEvent(e);
        return e.defaultPrevented;
    });
    expect(guarded).toBe(true);
    await expect(page.getByText('Perubahan belum disimpan ·',{exact:true})).toBeVisible();
    await jan1.focus();
    await page.getByRole('button',{name:'Salin bulan ke kanan',exact:true}).click();
    await expect(feb1).toHaveValue('4');
    await expect(sheet.locator('[aria-label="Jumlah bulan baris 1"]')).toHaveText('48,00');
    await page.getByRole('button',{name:'Undo',exact:true}).click();
    await expect(feb1).toHaveValue('3');
    await page.getByText('Kolom editor',{exact:true}).click();
    await page.getByLabel('Sembunyikan Volume',{exact:true}).check();
    await expect(sheet.getByRole('columnheader',{name:'Volume',exact:true})).toBeHidden();
    await page.getByLabel('Sembunyikan Volume',{exact:true}).uncheck();
    await expect(sheet.getByRole('columnheader',{name:'Volume',exact:true})).toBeVisible();
    await page.getByRole('button',{name:'Layar penuh',exact:true}).click();
    await expect(page.getByRole('button',{name:'Keluar layar penuh',exact:true})).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.getByRole('button',{name:'Layar penuh',exact:true})).toBeVisible();
    await paste(name2,'ATK spreadsheet\t0002\nNew spreadsheet line\t0003');
    await expect(sheet.getByRole('textbox',{name:'Uraian baris 3',exact:true})).toHaveValue('New spreadsheet line');
    await expect(sheet.getByRole('textbox',{name:'Kelompok baris 3',exact:true})).toHaveValue('Sheet Operasional');
    await expect(sheet.getByRole('textbox',{name:'Kode akun baris 3',exact:true})).toHaveValue('0003');
    await sheet.getByRole('textbox',{name:'Baris 3 Jan '+year,exact:true}).fill('1.500.000,50');
    await expect(sheet.getByLabel('Total baris 3',{exact:true})).toHaveText('1.500.000,50');
    await expect(page.getByText('Unit Tabel Uji · COST / Sheet Operasional',{exact:true}).locator('..')).toContainText('1.500.018,50');
    await page.getByRole('button',{name:'Tambah baris',exact:true}).click();
    await expect(sheet.getByRole('textbox',{name:'Uraian baris 4',exact:true})).toBeVisible();
    await page.getByRole('button',{name:'Buang baris baru 4',exact:true}).click();
    await expect(sheet.getByRole('textbox',{name:'Uraian baris 4',exact:true})).toHaveCount(0);
    await page.screenshot({path:info.outputPath('spreadsheet-mode.png'),fullPage:true});
    await page.getByRole('button',{name:'Simpan semua baris',exact:true}).click();
    await expect(sheet).toHaveCount(0);
    await page.reload();
    await expect(grid.getByRole('row').filter({has:page.getByText('Internet spreadsheet',{exact:true})})).toContainText('7,00');
    await expect(grid.getByRole('row').filter({has:page.getByText('ATK spreadsheet',{exact:true})})).toContainText('11,00');
    await expect(grid.getByRole('row').filter({has:page.getByText('New spreadsheet line',{exact:true})})).toContainText('1.500.000,50');
    await expect(page.getByRole('combobox',{name:'Baris per halaman',exact:true})).toHaveValue('100');
    page.once('dialog',dialog=>dialog.accept());
    await grid.getByRole('button',{name:'Duplikat kelompok Sheet Operasional',exact:true}).click();
    await expect(sheet.getByRole('textbox',{name:'Kelompok baris 3',exact:true})).toHaveValue('Sheet Operasional (Salinan)');
    await page.getByRole('button',{name:'Simpan semua baris',exact:true}).click();
    await expect(page.getByText('6 rincian sesuai filter',{exact:false})).toBeVisible();
    await expect(grid.getByText('Sheet Operasional (Salinan)',{exact:true})).toBeVisible();
    const widths=await page.evaluate(()=>({viewport:document.documentElement.clientWidth,page:document.documentElement.scrollWidth}));
    expect(widths.page).toBeLessThanOrEqual(widths.viewport+1);
});

test('workspace switches organizations and live advanced form options', async ({ page }, info) => {
    await login(page);
    await page.goto('/admin/rka-platform-workspace');
    await page.getByRole('button', { name: 'Organisasi Uji B', exact: true }).click();
    await expect(page.getByRole('combobox', { name: 'Siklus RKA' }).locator('option:checked')).toHaveText(/Siklus Uji B/);
    await page.getByRole('button', { name: 'Organisasi Uji A', exact: true }).click();
    await expect(page.getByRole('combobox', { name: 'Siklus RKA' }).locator('option:checked')).toHaveText(/Siklus Uji A/);
    await page.getByText('Bank Pertanyaan dan Penugasan', { exact: true }).click();
    const questionForm = page.locator('form').filter({ has: page.getByPlaceholder('Kode pertanyaan', { exact: true }) });
    await questionForm.locator('summary').click();
    await questionForm.getByLabel('Aktifkan aturan berbasis JSON').check();
    await expect(page.locator('textarea[wire\\:model="questionRulesJson"]')).toBeVisible();
    await questionForm.getByLabel('Aktifkan aturan berbasis JSON').uncheck();
    await expect(page.locator('textarea[wire\\:model="questionRulesJson"]')).toHaveCount(0);
    const code = `BROWSER-${info.project.name}-${Date.now()}`;
    await questionForm.getByPlaceholder('Kode pertanyaan', { exact: true }).fill(code);
    await questionForm.getByPlaceholder('Pertanyaan', { exact: true }).fill('Bagaimana hasil kegiatan tahun ini?');
    await questionForm.getByRole('button', { name: 'Simpan Pertanyaan', exact: true }).click();
    await expect(page.getByText('Pertanyaan ditambahkan.', { exact: true })).toBeVisible();
    await page.screenshot({ path: info.outputPath('workspace.png'), fullPage: true });
});

test('transition shortcuts open the correct panels and block premature global archiving', async ({ page }, info) => {
    await login(page);
    await page.goto('/admin/rka-platform-workspace');
    await page.waitForFunction(() => Boolean(window.Livewire?.all().length));
    const nav=page.getByRole('navigation', { name: 'Pintasan pekerjaan RKA' });
    await expect(nav).toBeVisible();
    await nav.getByRole('link', { name: 'Master RKA', exact: true }).click();
    await expect(page.locator('#rka-master')).toHaveAttribute('open','');
    await expect(page.getByText('Master unit Workspace', { exact: true })).toBeVisible();
    await nav.getByRole('link', { name: 'Arsip & migrasi', exact: true }).click();
    const audit=page.locator('#rka-legacy');
    await expect(audit).toHaveAttribute('open','');
    await audit.getByRole('button', { name: 'Periksa status transisi', exact: true }).click();
    const inventory=audit.getByRole('table', { name: 'Cakupan migrasi RKA lama', exact: true });
    await expect(inventory).toBeVisible();
    await expect(audit.getByText('Pengarsipan global belum tersedia.', { exact: false })).toBeVisible();
    await expect(audit.getByRole('button', { name: 'Arsipkan RKA Lama', exact: true })).toHaveCount(0);
    const row=inventory.getByRole('row').filter({ hasText: 'Unit Uji B' }).filter({ hasText: 'Investasi' });
    await expect(row).toHaveCount(1);
    await row.getByRole('button', { name: 'Petakan', exact: true }).click();
    const mapping=page.locator('#rka-legacy-mapping');
    await expect(mapping).toHaveAttribute('open','');
    await expect(mapping.getByText('Cakupan dipilih: Unit Uji B / Investasi', { exact: true })).toBeVisible();
    await page.screenshot({path: info.outputPath('rka-transisi.png')});
    await switchUser(page,'grid-maker@example.test');
    await page.goto('/admin/rka-platform-workspace');
    const scoped=page.getByRole('navigation', { name: 'Pintasan pekerjaan RKA' });
    await expect(scoped.getByRole('link', { name: 'Anggaran', exact: true })).toBeVisible();
    await expect(scoped.getByRole('link', { name: 'Master RKA', exact: true })).toHaveCount(0);
    await expect(scoped.getByRole('link', { name: 'Arsip & migrasi', exact: true })).toHaveCount(0);
});

test('retired KPI is replaced by budget preview and real draft entry', async ({ page }, info) => {
    await login(page);
    await page.goto('/admin/rka-platform-workspace');
    const organization = info.project.name === 'mobile' ? 'B' : 'A';
    await page.getByRole('button', { name: 'Organisasi Uji ' + organization, exact: true }).click();
    await expect(page.getByRole('combobox', { name: 'Siklus RKA' }).locator('option:checked')).toHaveText(`Siklus Uji ${organization} — 2026`);
    await expect(page.locator('summary').filter({ hasText: /\bKPI\b/ })).toHaveCount(0);

    const summary = page.locator('summary').filter({ hasText: /^Ringkasan Anggaran — Pratinjau Sebelum Sharing Budget$/ });
    await expect(summary).toBeVisible();
    const summaryPanel = summary.locator('..');
    await summaryPanel.getByPlaceholder('Contoh: TUITION, GRANT').fill('INCOME');
    await summaryPanel.getByPlaceholder('Contoh: SALARY, OPERATIONS').fill('EXPENSE, CAPITAL');
    await summaryPanel.getByRole('combobox', { name: 'Klasifikasi investasi', exact: true }).selectOption('split');
    await summaryPanel.getByRole('textbox', { name: 'Kode kategori investasi', exact: true }).fill('CAPITAL');
    await summaryPanel.getByRole('button', { name: 'Simpan Klasifikasi Anggaran', exact: true }).click();
    await expect(summaryPanel.getByRole('table')).toBeVisible();
    await expect(summaryPanel.getByText(/^Total organisasi: 0\.00 \(sebelum biaya bersama\)$/)).toBeVisible();

    // Read-only legacy mapping preview in the same configured cycle; no legacy or target writes.
    const legacy = page.locator('summary').filter({ hasText: /^Audit Referensi RKA Existing \(Baca Saja\)$/ });
    await legacy.click();
    const transfer = legacy.locator('..').locator('summary').filter({ hasText: /^Pindahkan anggaran aktif ke Workspace/ });
    await transfer.click();
    const mapping = transfer.locator('..');
    await mapping.getByRole('combobox', { name: 'Unit lama untuk pemetaan', exact: true }).selectOption({ label: 'Unit Uji B' });
    await mapping.getByRole('combobox', { name: 'Kategori lama untuk pemetaan', exact: true }).selectOption({ label: 'Pendapatan · Pendapatan' });
    await mapping.getByRole('combobox', { name: 'Unit tujuan pemetaan', exact: true }).selectOption({ label: 'Unit Organisasi ' + organization });
    await mapping.getByRole('combobox', { name: 'Kategori tujuan pemetaan', exact: true }).selectOption('INCOME');
    await mapping.getByRole('button', { name: 'Periksa pemetaan', exact: true }).click();
    await expect(mapping.getByText('Total rincian: 2.501,00', { exact: true })).toBeVisible();
    await expect(mapping.getByRole('button', { name: 'Pindahkan sebagai draf', exact: true })).toBeDisabled();
    // Changing a mapping must hide the old reviewed result immediately and must
    // not erase another explicitly chosen field when the server receives the edit.
    await mapping.getByRole('combobox', { name: 'Kategori tujuan pemetaan', exact: true }).selectOption('EXPENSE');
    await expect(mapping.getByText('Total rincian: 2.501,00', { exact: true })).toBeHidden();
    await mapping.getByRole('button', { name: 'Periksa pemetaan', exact: true }).click();
    await expect(mapping.getByText('Kategori tujuan harus memiliki arah pendapatan/biaya yang sama dengan sumber.', { exact: true })).toBeVisible();
    await mapping.getByRole('combobox', { name: 'Kategori tujuan pemetaan', exact: true }).selectOption('INCOME');
    await mapping.getByRole('button', { name: 'Periksa pemetaan', exact: true }).click();
    await expect(mapping.getByText('Total rincian: 2.501,00', { exact: true })).toBeVisible();
    await expect(mapping.getByRole('button', { name: 'Pindahkan sebagai draf', exact: true })).toBeDisabled();
    await mapping.screenshot({ path: info.outputPath('legacy-mapping-preview.png') });
    await legacy.click();

    const budget = page.locator('summary').filter({ hasText: /^Anggaran dan Sharing Budget$/ });
    if (info.project.name === 'mobile') await budget.tap();
    else { await budget.focus(); await budget.press('Enter'); }
    const panel = budget.locator('..');
    const draftSummary = panel.locator('summary').filter({ hasText: /^Siapkan draf anggaran$/ });
    if (info.project.name === 'mobile') await draftSummary.tap();
    else { await draftSummary.focus(); await draftSummary.press('Enter'); }
    const form = draftSummary.locator('..').locator('form');
    const name = 'Draft anggaran tanpa KPI ' + info.project.name;
    await form.getByPlaceholder('Nama anggaran').fill(name);
    await form.getByPlaceholder('Kategori anggaran').fill('EXPENSE');
    await form.getByRole('combobox', { name: 'Cara menghitung' }).selectOption('quantity_price');
    await form.getByLabel('Volume', { exact: true }).fill('2');
    await form.getByLabel('Harga satuan', { exact: true }).fill('617.28');
    await form.getByLabel('Harga satuan', { exact: true }).blur();
    await expect(form.getByText('Nominal otomatis: 1.234,56', { exact: true })).toBeVisible();
    await form.getByRole('combobox', { name: 'Unit anggaran' }).selectOption({ label: 'Unit Organisasi ' + organization });
    const periods = form.locator('summary').filter({ hasText: /^Rencana bulanan \(opsional\)$/ });
    await periods.click();
    await form.locator('#line-period-2026-01').fill('1234.56');
    const activity = form.locator('summary').filter({ hasText: /^Jadwal pelaksanaan kegiatan \(opsional\)$/ });
    await activity.click();
    await form.getByRole('combobox', { name: 'Jadwal kegiatan', exact: true }).selectOption('explicit');
    await form.getByRole('checkbox', { name: 'Kegiatan 2026-03', exact: true }).check();
    await form.getByRole('checkbox', { name: 'Kegiatan 2026-07', exact: true }).check();
    await form.getByRole('button', { name: 'Simpan draf anggaran', exact: true }).click();
    const row = panel.getByRole('article').filter({ has: page.getByRole('heading', { name, exact: true }) });
    await expect(row).toBeVisible();
    await expect(row).toContainText('1234.56');
    await expect(row).toContainText('Draf, belum disetujui');
    await expect(row).toContainText('Menunggu pemeriksa independen');
    await expect(row.getByRole('button', { name: 'Setujui anggaran', exact: true })).toHaveCount(0);

    await page.reload();
    await page.getByRole('button', { name: 'Organisasi Uji ' + organization, exact: true }).click();
    await expect(summaryPanel.getByPlaceholder('Contoh: SALARY, OPERATIONS')).toHaveValue('EXPENSE, CAPITAL');
    await expect(summaryPanel.getByRole('combobox', { name: 'Klasifikasi investasi', exact: true })).toHaveValue('split');
    await expect(summaryPanel.getByRole('textbox', { name: 'Kode kategori investasi', exact: true })).toHaveValue('CAPITAL');
    if (info.project.name === 'mobile') await budget.tap();
    else { await budget.focus(); await budget.press('Enter'); }
    await expect(row).toBeVisible();
    await expect(row).toContainText('1234.56');
    await expect(row).toContainText('Draf, belum disetujui');
    await expect(row.getByRole('button', { name: 'Setujui anggaran', exact: true })).toHaveCount(0);
    await row.locator('summary').filter({ hasText: /^Rencana bulanan$/ }).click();
    await expect(row.getByText('2026-01 · 1.234,56', { exact: true })).toBeVisible();
    await expect(row.getByText('Pelaksanaan: 2026-03, 2026-07', { exact: true })).toBeVisible();
    await expect(summaryPanel.getByText(/^Total organisasi: 0\.00 \(sebelum biaya bersama\)$/)).toBeVisible();
    await panel.screenshot({ path: info.outputPath('budget-without-kpi.png') });
    const reconciliation = page.locator('summary').filter({ hasText: /^Rekonsiliasi, Eliminasi Internal dan Realisasi Anggaran$/ });
    await expect(reconciliation.locator('..')).not.toHaveAttribute('open', '');
    const monev = page.getByRole('region', { name: 'Monitoring dan evaluasi anggaran', exact: true });
    await page.getByRole('button', { name: 'Lihat Monev anggaran', exact: true }).click();
    await expect(monev).toBeVisible();
    await expect(monev).toContainText('Pratinjau');
    await expect(monev).toContainText('Sisa pagu');
    await expect(monev).toContainText('— = belum tersedia');
    await expect(monev.locator('input, select, textarea')).toHaveCount(0);
    await monev.screenshot({ path: info.outputPath('monev-preview.png') });
    await page.getByRole('button', { name: 'Tutup Monev', exact: true }).click();
    await expect(monev).toHaveCount(0);
});

test('permission upload supports column mapping and duplicate reporting', async ({ page }, info) => {
    await login(page);
    await page.goto(routes().PermissionResource);
    await page.getByRole('button', { name: 'Impor permission', exact: true }).click();
    const dialog = page.getByRole('dialog');
    await page.locator('input[type=file]').setInputFiles({
        name: 'permissions.csv', mimeType: 'text/csv',
        buffer: Buffer.from(`description,name\nfirst,browser:${info.project.name}\nagain,browser:${info.project.name}\n`),
    });
    await dialog.getByLabel('Kolom nama permission').selectOption('1');
    await dialog.locator('button[type=submit]').click();
    await expect(page.getByText('1 permission dibuat; 1 duplikat dilewati.', { exact: true })).toBeVisible();
    await page.getByRole('searchbox', { name: 'Cari', exact: true }).fill(`browser:${info.project.name}`);
    await expect(page.getByText(`browser:${info.project.name}`, { exact: true }).first()).toBeVisible();
});

test('legacy export retains preview, column selection, XLSX download, and printing', async ({ page }) => {
    await login(page, 'unit-a@example.test');
    await rkaCategory(page);
    await page.getByRole('searchbox', { name: 'Cari', exact: true }).fill('Rincian');
    await expect(page.getByText('Rincian Unit Uji A', { exact: true })).toBeVisible();
    await expect(page.getByText('Rincian Unit Uji B', { exact: true })).toHaveCount(0);
    await page.getByRole('button', { name: 'Ekspor', exact: true }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByRole('textbox', { name: /^Nama berkas/ }).fill('anggaran-browser');
    await dialog.getByLabel('Pratinjau dan cetak').click();
    await expect(dialog.locator('iframe[title="Pratinjau ekspor"]')).toBeVisible();
    await expect(dialog.frameLocator('iframe').getByText('Rincian Unit Uji A', { exact: true })).toBeVisible();
    await expect(dialog.frameLocator('iframe').getByText('Rincian Unit Uji B', { exact: true })).toHaveCount(0);
    const downloadPromise = page.waitForEvent('download');
    await dialog.locator('button[type=submit]').filter({ hasNotText: 'Cetak' }).click();
    const download = await downloadPromise;
    expect(download.suggestedFilename()).toBe('anggaran-browser.xlsx');
    await page.getByRole('button', { name: 'Ekspor', exact: true }).click();
    const printDialog = page.getByRole('dialog');
    await page.evaluate(() => { window._legacyPrinted = false; window.Livewire.on('legacy-print', () => { window._legacyPrinted = true; }); });
    await printDialog.getByRole('button', { name: 'Cetak seluruh hasil', exact: true }).click();
    await expect.poll(() => page.evaluate(() => window._legacyPrinted)).toBe(true);
});

test('organization-only member has no legacy finance access and private files require authorization', async ({ page }) => {
    await login(page, 'member@example.test');
    await page.goto('/admin/rka-platform-workspace');
    await expect(page.getByRole('button', { name: 'Organisasi Uji A', exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Organisasi Uji B', exact: true })).toHaveCount(0);
    const response = await page.goto(routes().RkaResource);
    expect(response.status()).toBe(403);
    const evidence = await page.request.get('/rka-platform/evidence/999999/download');
    expect([403, 404]).toContain(evidence.status());
    const book = await page.request.get('/rka-platform/books/999999/download/pdf');
    expect([403, 404]).toContain(book.status());
});

test('logout invalidates the browser session', async ({ page }) => {
    await login(page);
    await page.locator('.fi-account-widget-logout-form button[type=submit]:visible').click();
    await expect(page).toHaveURL(/\/admin\/login$/);
    await page.goto('/admin/profile');
    await expect(page).toHaveURL(/\/admin\/login$/);
});

test('Filament limits repeated sign-in attempts from the same synthetic browser', async ({ page }) => {
    for (let attempt = 0; attempt < 5; attempt++) {
        await submitLogin(page, 'admin@example.test', 'invalid-synthetic-browser-password');
        await expect(page.getByText('Kredensial yang diberikan tidak dapat ditemukan.', { exact: true })).toBeVisible();
    }
    await submitLogin(page, 'admin@example.test', password);
    await expect(page.getByText('Terlalu banyak permintaan', { exact: true })).toBeVisible();
    await expect(page).toHaveURL(/\/admin\/login$/);
});

test('Shield roles and superadmin system pages work without exposing operational access', async ({ page }, info) => {
    test.setTimeout(180000);
    await login(page);
    const name = `shield-${info.project.name}-${Date.now()}`;
    await page.goto('/admin/roles/create');
    await page.getByRole('textbox', { name: /^Nama role/ }).fill(name);
    await page.locator('input[type=checkbox][value="read:unit"]').check();
    await page.getByRole('tab', { name: 'Permission tambahan', exact: true }).click();
    await page.locator('input[type=checkbox][value="Keep:Browser"]').check();
    await page.getByRole('button', { name: /^(Buat|Create)$/ }).click();
    await expect(page).not.toHaveURL(/\/admin\/roles\/create$/, { timeout: 45000 });
    await page.goto('/admin/roles');
    const row = page.getByRole('row').filter({ hasText: name });
    await expect(row).toBeVisible();
    await row.getByRole('link', { name: /^(Ubah|Edit)$/ }).click();
    await expect(page.locator('input[type=checkbox][value="read:unit"]')).toBeChecked();
    await page.getByRole('tab', { name: 'Permission tambahan', exact: true }).click();
    await expect(page.locator('input[type=checkbox][value="Keep:Browser"]')).toBeChecked();
    await page.goto('/admin/roles');
    await page.locator('.fi-ta-table thead input[type=checkbox]').check();
    await expect(page.locator('.fi-ta-table tbody input[type=checkbox]:checked').first()).toBeChecked();
    await page.locator('.fi-ta-table thead input[type=checkbox]').uncheck();
    const sort = page.locator('.fi-ta-table thead button').filter({ hasText: /Name|Nama/ }).first();
    await sort.click();
    await expect(sort.locator('xpath=ancestor::th')).toHaveAttribute('aria-sort', /ascending|descending/);
    await page.goto('/admin/system/activities');
    await expect(page.locator('.fi-ta-table tbody tr').first()).toBeVisible();
    await page.goto('/admin/system/health');
    await page.getByRole('button', { name: 'Periksa sekarang', exact: true }).click();
    await expect(page.getByText('Pemeriksaan terakhir:', { exact: false })).toBeVisible();
    await page.goto('/admin/system/logs');
    await expect(page.getByText('Browser plugin log', { exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: /Clear|Hapus|Bersihkan/ })).toHaveCount(0);
    await page.screenshot({ path: info.outputPath('system-logs.png'), fullPage: true });
    await switchUser(page, 'finance@example.test');
    for (const path of ['activities', 'health', 'logs']) expect((await page.goto(`/admin/system/${path}`)).status()).toBe(403);
});

test('wide financial tables keep sticky headers, drag scrolling, decimal editing and 500-row pagination', async ({ page }, info) => {
    test.setTimeout(300000);
    await login(page, 'unit-a@example.test');
    await rkaCategory(page);
    const editMode = page.getByRole('button', { name: 'Mode: Edit', exact: true });
    if (await editMode.count()) {
        await editMode.click();
        await expect(page.getByRole('button', { name: 'Mode: Normal', exact: true })).toBeVisible();
    }
    await page.locator('select:visible').filter({ has: page.locator('option[value="500"]') }).first().selectOption('500');
    await expect(page.locator('.fi-ta-table tbody tr')).toHaveCount(500, { timeout: 90000 });
    await expect.poll(() => page.evaluate(() => Boolean(window.filamentTableDragScrollInstalled && window.filamentTableStickyHeaderInstalled))).toBe(true);
    const table = page.locator('.fi-ta-table').first();
    const container = page.locator('.fi-ta-content-ctn').first();
    if (info.project.name === 'desktop') {
        const target = table.locator('thead th').nth(1);
        await target.scrollIntoViewIfNeeded();
        const box = await target.boundingBox();
        await page.mouse.move(box.x + Math.min(box.width / 2, 80), box.y + box.height / 2);
        await page.mouse.down();
        await page.mouse.move(box.x - 180, box.y + box.height / 2, { steps: 12 });
        await page.mouse.up();
        await expect.poll(() => container.evaluate(element => element.scrollLeft)).toBeGreaterThan(0);
    } else {
        await container.scrollIntoViewIfNeeded();
        const box = await container.boundingBox();
        const client = await page.context().newCDPSession(page);
        const startX = box.x + box.width * 0.8;
        const y = 400;
        await client.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x: startX, y }] });
        for (let step = 1; step <= 8; step++) await client.send('Input.dispatchTouchEvent', {
            type: 'touchMove', touchPoints: [{ x: startX - box.width * 0.6 * step / 8, y }],
        });
        await client.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
        await client.detach();
        await expect.poll(() => container.evaluate(element => element.scrollLeft)).toBeGreaterThan(0);
    }
    await table.evaluate(element => window.scrollTo(0, window.scrollY + element.getBoundingClientRect().top + 250));
    await expect(table.locator('thead')).toHaveClass(/fi-table-sticky-header-active/);
    await expect(table.locator('thead')).toHaveCount(1);
    await page.screenshot({ path: info.outputPath('table-500-sticky.png') });
    // Verify maximum page size separately from the many inline edit controls.
    await page.locator('select:visible').filter({ has: page.locator('option[value="500"]') }).first().selectOption('50');
    await expect(page.locator('.fi-ta-table tbody tr')).toHaveCount(50);
    await page.evaluate(() => window.scrollTo(0, 0));
    await page.getByRole('button', { name: 'Mode: Normal', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Mode: Edit', exact: true })).toBeVisible({ timeout: 120000 });
    const detail = page.locator('.fi-ta-table tbody tr').filter({ has: page.locator('input[value="Rincian Unit Uji A"]') });
    const price = detail.locator('input[type=number]').nth(1);
    const priceValue = info.project.name === 'mobile' ? '1250.85' : '1250.75';
    await price.fill(priceValue);
    const saved = page.waitForResponse(response => response.request().method() === 'POST' && response.url().includes('/livewire-'), { timeout: 120000 });
    await price.press('Tab');
    expect((await saved).status()).toBe(200);
    await expect.poll(() => price.inputValue().then(Number)).toBe(Number(priceValue));
    await page.reload();
    await expect.poll(() => page.locator('.fi-ta-table tbody tr').filter({ has: page.locator('input[value="Rincian Unit Uji A"]') }).locator('input[type=number]').nth(1).inputValue().then(Number)).toBe(Number(priceValue));
    await page.locator('select:visible').filter({ has: page.locator('option[value="500"]') }).first().selectOption('50');
    await expect(page.locator('.fi-ta-table tbody tr')).toHaveCount(50);
    await page.getByRole('button', { name: 'Mode: Edit', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Mode: Normal', exact: true })).toBeVisible();
});

test('dynamic RKA categories support manual input, exact large cents, filtered export and deactivation', async ({ page }, info) => {
    test.setTimeout(240000);
    await login(page);
    expect(await page.getByRole('link', { name: 'RKA Lama', exact: true }).count()).toBe(1);
    for (const name of ['RKA Investasi', 'RKA Maintenance', 'RKA Consumable', 'RKA Operasional', 'RKA Gaji', 'RKA Pendapatan']) {
        expect(await page.getByRole('link', { name, exact: true }).count()).toBe(0);
    }
    const categoryName = `Pelatihan ${info.project.name}`;
    await page.goto(routes().RkaCategoryResource);
    await page.waitForFunction(() => Boolean(window.Livewire?.all().length));
    await page.getByRole('button', { name: 'Tambah kategori', exact: true }).click();
    // Filament's outer role container can have no box: verify the heading and
    // interact with the visible, focusable controls in the active dialog.
    const activeDialog = () => page.locator('[role="dialog"][aria-modal="true"].fi-modal-open');
    const title = page.getByRole('heading', { name: 'Buat Kategori RKA', exact: true });
    let dialog = activeDialog().filter({ has: title });
    await expect(dialog.getByRole('heading', { name: 'Buat Kategori RKA', exact: true })).toBeVisible();
    const categoryInput = dialog.getByRole('textbox', { name: /^Nama kategori/ });
    await expect(categoryInput).toBeVisible();
    await categoryInput.click();
    await expect(categoryInput).toBeFocused();
    await categoryInput.fill(categoryName);
    await dialog.getByRole('textbox', { name: /^Kode kategori/ }).fill(`training-${info.project.name}`);
    await dialog.getByRole('combobox', { name: /^Jenis/ }).selectOption('expense');
    await dialog.getByRole('combobox', { name: /^Perhitungan/ }).selectOption('manual');
    await dialog.getByRole('textbox', { name: /^Awalan kode dokumen/ }).fill(info.project.name === 'mobile' ? 'PTM' : 'PTD');
    await dialog.getByRole('spinbutton', { name: /^Urutan/ }).fill('7');
    await dialog.getByRole('button', { name: /^(Buat|Create)$/ }).click();
    await expect(categoryInput).toBeHidden();
    await expect(page.getByRole('row').filter({ has: page.getByText(categoryName, { exact: true }) })).toBeVisible();
    await rkaCategory(page, categoryName);
    await page.getByRole('button', { name: 'Tambah RKA', exact: true }).click();
    dialog = activeDialog();
    await dialog.getByRole('textbox', { name: /^Uraian/ }).fill(`Pelatihan manual ${info.project.name}`);
    await dialog.getByRole('combobox', { name: /^Unit/ }).selectOption({ label: 'Unit Uji A' });
    await expect(dialog.getByRole('spinbutton', { name: /^Volume/ })).toBeHidden();
    await dialog.getByRole('spinbutton', { name: /^Total manual/ }).fill('1234.56');
    await dialog.getByRole('spinbutton', { name: /^Januari/ }).fill('1234.56');
    await dialog.getByRole('button', { name: /^(Buat|Create)$/ }).click();
    await expect(dialog.getByRole('heading').first()).toBeHidden();
    const row = page.getByRole('row').filter({ hasText: `Pelatihan manual ${info.project.name}` });
    await expect(row.getByText('1.234,56', { exact: true }).first()).toBeVisible();
    await row.getByRole('button', { name: /^(Ubah|Edit)$/ }).click();
    dialog = activeDialog();
    await dialog.getByRole('spinbutton', { name: /^Total manual/ }).fill('999999999999999.99');
    await dialog.getByRole('button', { name: /^Simpan/ }).click();
    await expect(dialog.getByRole('heading').first()).toBeHidden();
    await page.getByRole('button', { name: 'Ekspor', exact: true }).click();
    dialog = activeDialog();
    await dialog.getByRole('textbox', { name: /^Nama berkas/ }).fill(`kategori-${info.project.name}`);
    await dialog.getByRole('combobox', { name: /^Format/ }).selectOption('csv');
    const downloadPromise = page.waitForEvent('download');
    await dialog.locator('button[type=submit]').filter({ hasNotText: 'Cetak' }).click();
    const download = await downloadPromise;
    const output = info.outputPath('manual-category.csv'); await download.saveAs(output);
    const csv = fs.readFileSync(output, 'utf8');
    expect(csv).toContain('999999999999999.99');
    expect(csv).toContain(`Pelatihan manual ${info.project.name}`);
    expect(csv).not.toContain('Rincian Unit Uji A');
    await row.getByRole('button', { name: /^(Ubah|Edit)$/ }).click();
    dialog = activeDialog();
    await dialog.getByRole('spinbutton', { name: /^Total manual/ }).fill('1234.56');
    await dialog.getByRole('button', { name: /^Simpan/ }).click();
    await expect(dialog.getByRole('heading').first()).toBeHidden();
    await page.goto(routes().RkaCategoryResource);
    await page.getByRole('row').filter({ hasText: categoryName }).getByRole('button', { name: /^(Ubah|Edit)$/ }).click();
    dialog = activeDialog();
    await dialog.getByRole('switch', { name: 'Aktif untuk anggaran baru', exact: true }).click();
    await dialog.getByRole('button', { name: /^Simpan/ }).click();
    await expect(dialog.getByRole('heading').first()).toBeHidden();
    await rkaCategory(page, `${categoryName} (nonaktif)`);
    await expect(page.getByText(`Pelatihan manual ${info.project.name}`, { exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Tambah RKA', exact: true })).toHaveCount(0);
    await page.screenshot({ path: info.outputPath('unified-rka-category.png'), fullPage: true });
});

test('budget review gives one primary action without hiding available setup', async ({ page }, info) => {
    await login(page);
    const open = async (summary) => {
        if (info.project.name === 'mobile') await summary.tap();
        else {
            await summary.focus();
            await summary.press('Enter');
        }
    };
    const sectionSummary = page.locator('summary').filter({ hasText: /^Anggaran dan Sharing Budget$/ });
    const section = sectionSummary.locator('..');
    const openWorkspace = async () => {
        await page.goto('/admin/rka-platform-workspace');
        await open(sectionSummary);
    };
    await openWorkspace();
    const visibleActions = section.locator('button:visible');
    await expect(visibleActions).toHaveCount(1);
    await expect(section.getByRole('button', { name: 'Setujui anggaran', exact: true })).toBeVisible();
    await expect(section.getByText('Penyusun belum tercatat.', { exact: true })).toBeVisible();
    await expect(page.locator('#rka-my-tasks')).toContainText('Tidak ada tugas yang masuk ke daftar Anda.');
    await page.screenshot({ path: info.outputPath('budget-review-initial.png'), fullPage: true });

    const sharing = section.locator('summary').filter({ hasText: /^Pengaturan Sharing Budget$/ });
    const sharingAction = section.getByRole('button', { name: 'Hitung Alokasi Draft', exact: true });
    await expect(sharingAction).toBeHidden();
    await open(sharing);
    await expect(sharingAction).toBeVisible();
    await open(sharing);
    await expect(sharingAction).toBeHidden();

    const draftSummary = section.locator('summary').filter({ hasText: /^Siapkan draf anggaran$/ });
    await open(draftSummary);
    const draftForm = draftSummary.locator('..').locator('form');
    const draftName = `Draf tinjauan ${info.project.name}`;
    await draftForm.getByPlaceholder('Nama anggaran').fill(draftName);
    await draftForm.getByPlaceholder('Kategori anggaran').fill('expense');
    await draftForm.getByPlaceholder('Nominal', { exact: true }).fill('1234.56');
    await draftForm.getByRole('button', { name: 'Simpan draf anggaran', exact: true }).click();
    const row = section.getByRole('article').filter({ has: page.getByRole('heading', { name: draftName, exact: true }) });
    await expect(row).toContainText('Menunggu pemeriksa independen');
    await expect(row.getByRole('button', { name: 'Setujui anggaran', exact: true })).toHaveCount(0);
    await expect(row).toContainText('1234.56');
    await page.screenshot({ path: info.outputPath('budget-review-author.png'), fullPage: true });

    await switchUser(page, 'reviewer@example.test');
    await openWorkspace();
    await expect(row).toContainText('Anda dapat meninjau draf ini.');
    await expect(row.getByRole('button')).toHaveCount(1);
    await page.screenshot({ path: info.outputPath('budget-review-independent.png'), fullPage: true });
    await row.getByRole('button', { name: 'Setujui anggaran', exact: true }).click();
    await expect(row).toContainText('Disetujui');
    await expect(row).toContainText('1234.56');
    await expect(row.getByRole('button')).toHaveCount(0);
});

test('budget inbox opens the exact older draft and does not approve the near duplicate', async ({ page }, info) => {
    await login(page, 'inbox-reviewer@example.test');
    await page.goto('/admin/rka-platform-workspace');
    const name = `Uji anggaran sama ${info.project.name}`;
    const task = page.locator('#rka-my-tasks > div').filter({ has: page.getByText(name, { exact: true }) });
    await expect(task).toContainText('Unit: Unit Inbox A · Kategori: fixture-expense');
    const summary = page.locator('summary').filter({ hasText: /^Anggaran dan Sharing Budget$/ });
    const section = summary.locator('..');
    const matching = section.getByRole('article', { name, exact: true });
    await summary.click();
    await expect(matching).toHaveCount(1);
    await expect(matching).toContainText('Unit: Unit Inbox B');
    await summary.click();
    const open = task.getByRole('button', { name: 'Tinjau anggaran', exact: true });
    if (info.project.name === 'mobile') await open.tap();
    else { await open.focus(); await open.press('Enter'); }
    const selected = matching.filter({ hasText: 'Unit: Unit Inbox A' });
    const nearby = matching.filter({ hasText: 'Unit: Unit Inbox B' });
    await expect(selected).toBeFocused();
    await expect(selected).toBeInViewport();
    await expect(selected).toContainText('Draf, belum disetujui');
    await expect(nearby).toContainText('Disetujui');
    await expect(nearby.getByRole('button')).toHaveCount(0);
    await selected.getByRole('button', { name: 'Setujui anggaran', exact: true }).click();
    await expect(selected).toContainText('Disetujui');
    await expect(selected).toContainText('1234.56');
    await expect(nearby).toContainText('Disetujui');
    await expect(nearby).toContainText('1234.56');
    await expect(task).toHaveCount(0);
    await page.getByRole('combobox', { name: 'Siklus RKA' }).selectOption({ label: 'Siklus Inbox Lama — 2025' });
    await expect(section.getByText('Belum ada baris anggaran untuk siklus ini.', { exact: true })).toBeVisible();
    await expect(matching).toHaveCount(0);
});

test('budget simulation compares signed IDR amounts without creating or changing a budget', async ({ page }, info) => {
    await login(page, 'inbox-reviewer@example.test');
    await page.goto('/admin/rka-platform-workspace');
    const budget = page.locator('summary').filter({ hasText: /^Anggaran dan Sharing Budget$/ });
    const opener = page.locator('summary').filter({ hasText: /^Simulasi perubahan anggaran$/ });
    const open = async (element) => {
        if (info.project.name === 'mobile') await element.tap();
        else { await element.focus(); await element.press('Enter'); }
    };
    await open(budget);
    const panel = opener.locator('..');
    await expect(panel.getByText('Simulasi saja.', { exact: false })).toBeHidden();
    await open(opener);
    const unit = panel.getByLabel('Unit simulasi', { exact: true });
    await unit.selectOption({ label: 'Unit Inbox A' });
    const first = panel.getByLabel('Anggaran disetujui 1', { exact: true });
    const second = panel.getByLabel('Anggaran disetujui 2', { exact: true });
    const firstRow = panel.getByRole('group', { name: 'Baris 1', exact: true });
    const secondRow = panel.getByRole('group', { name: 'Baris 2 (opsional)', exact: true });
    const firstBaseline = firstRow.locator('[aria-live="polite"]');
    const secondBaseline = secondRow.locator('[aria-live="polite"]');
    const amount1 = firstRow.getByLabel('Nilai baru setelah perubahan (IDR)', { exact: true });
    const amount2 = secondRow.getByLabel('Nilai baru setelah perubahan (IDR)', { exact: true });
    const total = panel.getByRole('status', { name: 'Total simulasi anggaran' });
    const result = panel.getByRole('region', { name: 'Hasil simulasi anggaran' });
    const heading = result.getByRole('heading', { name: 'Hasil simulasi (tidak disimpan)' });
    const options = first.locator('option');
    const op = options.filter({ hasText: /^Pagu simulasi fiktif · operasional · #/ });
    const allowance = options.filter({ hasText: /^Pagu simulasi fiktif · tunjangan · #/ });
    await expect(op).toHaveCount(1);
    await expect(allowance).toHaveCount(1);
    const opId = await op.getAttribute('value');
    const allowanceId = await allowance.getAttribute('value');
    await first.selectOption(opId);
    await expect(firstBaseline).toContainText('Nilai disetujui saat ini: Rp 12.000.000,00');
    await expect(secondBaseline).toBeEmpty();
    const search = panel.getByLabel('Cari baris disetujui', { exact: true });
    await search.fill('#99999999');
    await expect(first.locator('option')).toHaveCount(2);
    await expect(first).toHaveValue(opId);
    await search.fill(`#${allowanceId}`);
    await expect(first.locator('option')).toHaveCount(3);
    await expect(first).toHaveValue(opId);
    await second.selectOption(allowanceId);
    await expect(amount1).toHaveAccessibleDescription('Nilai disetujui saat ini: Rp 12.000.000,00');
    await expect(amount2).toHaveAccessibleDescription('Nilai disetujui saat ini: Rp 0,00');
    await expect(heading).toBeHidden();
    const displayedCents = async (baseline) => BigInt((await baseline.innerText()).match(/Rp ([\d.]+,\d{2})/)[1].replace(/[.,]/g, ''));
    const formattedInput = (cents) => `${cents / 100n}.${String(cents % 100n).padStart(2, '0')}`;
    const transferCents = 200000000n;
    await amount1.fill(formattedInput(await displayedCents(firstBaseline) - transferCents));
    await amount2.fill(formattedInput(await displayedCents(secondBaseline) + transferCents));
    await expect(amount1).toHaveValue('10000000.00');
    await expect(amount2).toHaveValue('2000000.00');
    const simulate = panel.getByRole('button', { name: 'Lihat simulasi', exact: true });
    await expect(panel.locator('button:visible')).toHaveCount(1);
    if (info.project.name === 'mobile') {
        await expect.poll(() => panel.evaluate((element) => element.scrollWidth - element.clientWidth)).toBeLessThanOrEqual(1);
    }
    await panel.screenshot({ path: info.outputPath('budget-preview-before-submit.png') });
    if (info.project.name === 'mobile') await simulate.tap();
    else { await simulate.focus(); await expect(simulate).toBeFocused(); await simulate.press('Enter'); }
    await expect(heading).toBeVisible();
    await expect(result).toContainText('Rp 12.000.000,00');
    await expect(result).toContainText('Rp 10.000.000,00');
    await expect(result).toContainText('−Rp 2.000.000,00');
    await expect(result).toContainText('+Rp 2.000.000,00');
    await expect(total).toContainText(/Total baris dipilih: Rp 12\.000\.000,00\s*→\s*Rp 12\.000\.000,00 · Selisih Rp 0,00/);
    const totalBottom = (await total.boundingBox()).y + (await total.boundingBox()).height;
    expect((await result.locator('article').first().boundingBox()).y).toBeGreaterThan(totalBottom);
    await panel.screenshot({ path: info.outputPath('budget-preview.png') });

    await second.selectOption(opId);
    await simulate.click();
    await expect(panel.getByRole('alert')).toContainText('Pilih baris anggaran yang berbeda');
    await expect(heading).toBeHidden();
    await second.selectOption(allowanceId);
    await amount1.fill('10000000.001');
    await simulate.click();
    await expect(panel.getByRole('alert')).toContainText('maksimal 2 angka desimal');
    await expect(heading).toBeHidden();

    await unit.selectOption({ label: 'Unit Inbox B' });
    await expect(heading).toBeHidden();
    await expect(firstBaseline).toBeEmpty();
    await expect(secondBaseline).toBeEmpty();
    await expect(options.filter({ hasText: /^Pagu simulasi fiktif · tunjangan · #/ })).toHaveCount(0);
    await search.fill('Pagu simulasi fiktif');
    const otherOp = options.filter({ hasText: /^Pagu simulasi fiktif · operasional · #/ });
    await expect(otherOp).toHaveCount(1);
    const otherId = await otherOp.getAttribute('value');
    expect(otherId).not.toBe(opId);
    await first.selectOption(otherId);
    await expect(amount1).toHaveAccessibleDescription('Nilai disetujui saat ini: Rp 5.000.000,00');
    await amount1.fill('5000000.00');
    await simulate.click();
    await expect(result).toContainText(/Rp 5\.000\.000,00\s*→\s*Rp 5\.000\.000,00 · Selisih Rp 0,00/);
    await page.reload();
    await expect(heading).toBeHidden();
    await open(budget);
    await open(opener);
    await unit.selectOption({ label: 'Unit Inbox A' });
    await first.selectOption(opId);
    await expect(amount1).toHaveAccessibleDescription('Nilai disetujui saat ini: Rp 12.000.000,00');
    await amount1.fill('12000000.00');
    await simulate.click();
    await expect(result).toContainText(/Rp 12\.000\.000,00\s*→\s*Rp 12\.000\.000,00 · Selisih Rp 0,00/);

    await search.fill('Rencana bulanan fiktif');
    await expect(panel.locator('form[data-search]')).toHaveAttribute('data-search', 'Rencana bulanan fiktif');
    const scheduled = options.filter({ hasText: /^Rencana bulanan fiktif · operasional · #/ });
    await expect(scheduled).toHaveCount(1);
    await expect(first).toBeEnabled();
    await first.selectOption(await scheduled.getAttribute('value'));
    const january = firstRow.locator('#revision-period-0-2026-01');
    const february = firstRow.locator('#revision-period-0-2026-02');
    await expect(january).toHaveValue('60000.00');
    await expect(february).toHaveValue('40000.00');
    await expect(amount1).toHaveCount(0);
    await january.fill('50000.00');
    await february.fill('50000.00');
    await simulate.click();
    await expect(total).toContainText('Selisih Rp 0,00');
    await expect(result).toContainText('2026-01 · Rp 60.000,00 → Rp 50.000,00');
    await expect(result.getByRole('button', { name: 'Ajukan revisi', exact: true })).toBeVisible();
});

test('budget revision uses existing simulation and independent task review', async ({ page }, info) => {
    test.setTimeout(180000);
    const selectFixtureCycle = async () => {
        if (!info.retry) return;
        const year = info.project.name === 'desktop' ? 2023 : 2024;
        const cycle = page.getByRole('combobox', { name: 'Siklus RKA' });
        const value = await cycle.locator('option').filter({ hasText: 'Siklus Ulang ' + info.project.name + ' — ' + year }).getAttribute('value');
        await cycle.selectOption(value);
        await expect(cycle).toHaveValue(value);
        await expect(page.locator('#rka-cycle-context')).toHaveAttribute('data-cycle-id', value);
    };
    await login(page, 'inbox-maker@example.test');
    await page.goto('/admin/rka-platform-workspace');
    await selectFixtureCycle();
    const budget = page.locator('summary').filter({ hasText: /^Anggaran dan Sharing Budget$/ });
    const opener = page.locator('summary').filter({ hasText: /^Simulasi perubahan anggaran$/ });
    await budget.click();
    await opener.click();
    const panel = opener.locator('..');
    const simulation = panel.locator('form[data-search]');
    const unit = panel.getByLabel('Unit simulasi', { exact: true });
    const source = await unit.locator('option').filter({ hasText: /^Unit Inbox A$/ }).getAttribute('value');
    const selectUnit = async () => {
        await unit.selectOption(source);
        await expect(simulation).toHaveAttribute('data-unit', source);
        await expect(simulation).toHaveAttribute('data-destination', '');
        await expect(simulation).toHaveAttribute('data-search', '');
    };
    const searchFor = async (term) => {
        const search = panel.getByLabel('Cari baris disetujui', { exact: true });
        await expect(search).toBeEnabled();
        await search.fill(term);
        await expect(simulation).toHaveAttribute('data-search', term);
    };
    await selectUnit();
    const name = 'Pagu revisi fiktif ' + info.project.name;
    const reason = 'Revisi kebutuhan ' + info.project.name;
    await searchFor(name);
    const line = panel.getByLabel('Anggaran disetujui 1', { exact: true });
    const option = line.locator('option').filter({ hasText: name });
    await expect(option).toHaveCount(1);
    await expect(line).toBeEnabled();
    await line.selectOption(await option.getAttribute('value'));
    await expect(panel.getByText('Nilai disetujui saat ini: Rp 250.000,00')).toBeVisible();
    await panel.getByRole('group', { name: 'Baris 1', exact: true }).getByLabel('Nilai baru setelah perubahan (IDR)').fill('275000.50');
    await panel.getByRole('button', { name: 'Lihat simulasi', exact: true }).click();
    await panel.getByLabel('Alasan revisi (opsional bila hanya simulasi)').fill(reason);
    await panel.getByRole('button', { name: 'Ajukan revisi', exact: true }).click();
    const history = page.locator('#rka-budget-revisions');
    const row = history.getByRole('article').filter({ hasText: reason });
    await expect(row).toContainText('Menunggu keputusan');
    await expect(row).toContainText('Rp 250.000,00');
    await expect(row).toContainText('Rp 275.000,50');
    await expect(row.getByRole('button', { name: 'Setujui dan terapkan' })).toHaveCount(0);
    await expect(row.getByRole('button', { name: 'Batalkan pengajuan' })).toBeVisible();

    await switchUser(page, 'inbox-reviewer@example.test');
    await page.goto('/admin/rka-platform-workspace');
    await selectFixtureCycle();
    const task = page.locator('#rka-my-tasks').getByText(reason, { exact: true }).locator('../..');
    await task.getByRole('button', { name: 'Tinjau revisi', exact: true }).click();
    await expect(row).toBeVisible();
    await expect(row).toBeFocused();
    await expect(row.getByRole('button', { name: 'Batalkan pengajuan' })).toHaveCount(0);
    page.once('dialog', dialog => dialog.accept());
    await row.getByRole('button', { name: 'Setujui dan terapkan', exact: true }).click();
    await expect(row).toContainText('Diterapkan');
    await expect(page.locator('#rka-my-tasks').getByText(reason, { exact: true })).toHaveCount(0);
    await opener.click();
    await selectUnit();
    await searchFor(name);
    await expect(option).toHaveCount(1);
    await expect(line).toBeEnabled();
    await line.selectOption(await option.getAttribute('value'));
    await expect(panel.getByText('Nilai disetujui saat ini: Rp 275.000,50')).toBeVisible();
    await history.screenshot({ path: info.outputPath('budget-revision-applied.png') });

    // Reuse the same simulation and reviewer flow for an inter-unit transfer.
    const destination = panel.getByLabel('Transfer ke unit lain (opsional)');
    const destinationId = await destination.locator('option').filter({ hasText: /^Unit Inbox B$/ }).getAttribute('value');
    await destination.selectOption(destinationId);
    await expect(simulation).toHaveAttribute('data-destination', destinationId);
    await expect(simulation).toHaveAttribute('data-search', '');
    await expect(panel.getByRole('group', { name: 'Anggaran asal', exact: true })).toBeVisible();
    await searchFor(name);
    await expect(option).toHaveCount(1);
    await expect(line).toBeEnabled();
    await line.selectOption(await option.getAttribute('value'));
    const destinationName = 'Tujuan transfer fiktif ' + info.project.name;
    await expect(panel.getByRole('group', { name: 'Anggaran asal', exact: true })).toContainText('Nilai disetujui saat ini: Rp 275.000,50');
    await searchFor(destinationName);
    const destinationLine = panel.getByLabel('Anggaran disetujui 2', { exact: true });
    const destinationOption = destinationLine.locator('option').filter({ hasText: destinationName });
    await expect(destinationOption).toHaveCount(1);
    await expect(destinationLine).toBeEnabled();
    await destinationLine.selectOption(await destinationOption.getAttribute('value'));
    await expect(panel.getByText('Nilai disetujui saat ini: Rp 275.000,50')).toBeVisible();
    await expect(panel.getByText('Nilai disetujui saat ini: Rp 100.000,00')).toBeVisible();
    await expect(panel.getByLabel('Nominal transfer (IDR)', { exact: true })).toHaveCount(1);
    await panel.getByLabel('Nominal transfer (IDR)', { exact: true }).fill('25000.50');
    await panel.getByRole('button', { name: 'Lihat simulasi', exact: true }).click();
    await expect(panel.getByRole('status', { name: 'Total simulasi anggaran' })).toContainText('Selisih Rp 0,00');
    const transferReason = 'Transfer kebutuhan ' + info.project.name;
    await panel.getByLabel('Alasan revisi (opsional bila hanya simulasi)').fill(transferReason);
    await panel.getByRole('button', { name: 'Ajukan revisi', exact: true }).click();
    const transfer = history.getByRole('article').filter({ hasText: transferReason });
    await expect(transfer).toContainText('Unit Inbox A');
    await expect(transfer).toContainText('Unit Inbox B');
    await expect(transfer).toContainText('Rp 250.000,00');
    await expect(transfer).toContainText('Rp 125.000,50');
    await expect(transfer.getByRole('button', { name: 'Setujui dan terapkan' })).toHaveCount(0);

    await switchUser(page, 'inbox-maker@example.test');
    await page.goto('/admin/rka-platform-workspace');
    await selectFixtureCycle();
    const transferTask = page.locator('#rka-my-tasks').getByText(transferReason, { exact: true }).locator('../..');
    await transferTask.getByRole('button', { name: 'Tinjau revisi', exact: true }).click();
    await expect(transfer).toBeFocused();
    page.once('dialog', dialog => dialog.accept());
    await transfer.getByRole('button', { name: 'Setujui dan terapkan', exact: true }).click();
    await expect(transfer).toContainText('Diterapkan');
    await expect(page.locator('#rka-my-tasks').getByText(transferReason, { exact: true })).toHaveCount(0);
    await history.screenshot({ path: info.outputPath('budget-transfer-applied.png') });
    // Same independent revision inbox, but no monetary controls in activity-only mode.
    await opener.click();
    await selectUnit();
    await panel.getByRole('checkbox', { name: 'Hanya koreksi jadwal kegiatan', exact: true }).check();
    await expect(panel.getByLabel('Transfer ke unit lain (opsional)')).toHaveCount(0);
    await searchFor(name);
    await expect(option).toHaveCount(1);
    await line.selectOption(await option.getAttribute('value'));
    await expect(panel.getByText('Nilai disetujui saat ini: Rp 250.000,00')).toBeVisible();
    await expect(panel.getByLabel('Nilai baru setelah perubahan (IDR)')).toHaveCount(0);
    const year = info.retry ? (info.project.name === 'desktop' ? 2023 : 2024) : 2026;
    await panel.getByRole('checkbox', { name: 'Kegiatan 1 ' + year + '-03', exact: true }).check();
    await panel.getByRole('checkbox', { name: 'Kegiatan 1 ' + year + '-07', exact: true }).check();
    await panel.getByRole('button', { name: 'Lihat simulasi', exact: true }).click();
    await expect(panel.getByRole('status', { name: 'Total simulasi anggaran' })).toContainText('Selisih Rp 0,00');
    await expect(panel.getByText('Usulan: ' + year + '-03, ' + year + '-07', { exact: true })).toBeVisible();
    const activityReason = 'Koreksi jadwal ' + info.project.name;
    await panel.getByLabel('Alasan revisi (opsional bila hanya simulasi)').fill(activityReason);
    await panel.getByRole('button', { name: 'Ajukan revisi', exact: true }).click();
    const activity = history.getByRole('article').filter({ hasText: activityReason });
    await expect(activity).toContainText('Menunggu keputusan');
    await expect(activity).toContainText('Nominal dan jadwal pembayaran tetap.');
    await switchUser(page, 'inbox-reviewer@example.test');
    await page.goto('/admin/rka-platform-workspace');
    await selectFixtureCycle();
    const activityTask = page.locator('#rka-my-tasks').getByText(activityReason, { exact: true }).locator('../..');
    await activityTask.getByRole('button', { name: 'Tinjau revisi', exact: true }).click();
    await expect(activity).toBeFocused();
    page.once('dialog', dialog => dialog.accept());
    await activity.getByRole('button', { name: 'Setujui dan terapkan', exact: true }).click();
    await expect(activity).toContainText('Diterapkan');
    await expect(activityTask).toHaveCount(0);
    await history.screenshot({ path: info.outputPath('activity-revision-applied.png') });
});

test('sharing revision keeps approved baseline and uses existing review inbox', async ({ page }, info) => {
    test.setTimeout(120000);
    await login(page, 'inbox-maker@example.test');
    await page.goto('/admin/rka-platform-workspace');
    const budget = page.locator('summary').filter({ hasText: /^Anggaran dan Sharing Budget$/ });
    const sharing = page.locator('summary').filter({ hasText: /^Pengaturan Sharing Budget$/ });
    const panel = sharing.locator('..');
    await budget.click();
    await sharing.click();
    // A failed attempt may have committed a proposal. Never reuse its cost pool.
    const suffix = info.project.name + (info.retry ? '-retry' : '');
    const name = 'Biaya bersama fiktif ' + suffix;
    const reason = 'Penyesuaian biaya ' + suffix;
    const row = panel.getByRole('article').filter({ has: page.getByText(name, { exact: true }) });
    await expect(row).toContainText('Nominal: 120.000,00');
    await row.getByRole('button', { name: 'Revisi alokasi', exact: true }).click();
    await expect(panel.getByRole('heading', { name: 'Revisi Sharing Budget: ' + name })).toBeVisible();
    await panel.getByLabel('Nominal usulan', { exact: true }).fill('150000.00');
    await panel.getByLabel('Alasan revisi Sharing Budget', { exact: true }).fill(reason);
    await panel.getByRole('button', { name: 'Ajukan revisi alokasi', exact: true }).click();
    await expect(row).toContainText('Revisi menunggu keputusan');
    await expect(row).toContainText('Pagu berlaku: 120.000,00');
    await expect(row).toContainText('50.000,00');
    await expect(row).toContainText('100.000,00');
    await expect(row.getByRole('button', { name: 'Setujui Alokasi', exact: true })).toHaveCount(0);
    await expect(row.getByRole('button', { name: 'Batalkan revisi', exact: true })).toBeVisible();
    await switchUser(page, 'inbox-reviewer@example.test');
    await page.goto('/admin/rka-platform-workspace');
    const task = page.locator('#rka-my-tasks').getByText(name, { exact: true }).locator('../..');
    await task.getByRole('button', { name: 'Tinjau alokasi', exact: true }).click();
    await expect(row).toBeVisible();
    await expect(row).toBeFocused();
    await row.getByRole('button', { name: 'Setujui Alokasi', exact: true }).click();
    await expect(row).toContainText('Disetujui');
    await expect(row).toContainText('Nominal: 150.000,00');
    await expect(row.getByText('Pagu berlaku:', { exact: false })).toHaveCount(0);
    await expect(task).toHaveCount(0);
    await row.getByText('Riwayat revisi', { exact: true }).click();
    await expect(row).toContainText('Diterapkan');
    await row.screenshot({ path: info.outputPath('sharing-revision-applied.png') });
});

test('budget XLSX template previews and imports only confirmed drafts', async ({ page }, info) => {
    test.setTimeout(120000);
    await login(page, 'inbox-maker@example.test');
    await page.goto('/admin/rka-platform-workspace');
    await page.getByRole('combobox', { name: 'Siklus RKA' }).selectOption({ label: 'Siklus Impor Uji — 2022' });
    await page.locator('summary').filter({ hasText: /^Anggaran dan Sharing Budget$/ }).click();
    await page.locator('summary').filter({ hasText: /^Siapkan draf anggaran$/ }).click();
    const disclosure = page.locator('summary').filter({ hasText: /^Impor anggaran dari Excel$/ });
    await disclosure.click();
    const panel = disclosure.locator('..');
    await panel.getByRole('combobox', { name: 'Unit tujuan impor', exact: true }).selectOption({ label: 'Unit Inbox A' });
    const downloadPromise = page.waitForEvent('download');
    await panel.getByRole('button', { name: 'Unduh template', exact: true }).click();
    const download = await downloadPromise;
    const file = info.outputPath('anggaran-import.xlsx');
    await download.saveAs(file);
    const name = 'Impor browser ' + info.project.name + '-' + info.retry;
    // Fill the actual downloaded template, not a parallel fixture format.
    execFileSync(process.env.PHP_BINARY || 'php', ['-r',
        'require "vendor/autoload.php"; $w=(new PhpOffice\\PhpSpreadsheet\\Reader\\Xlsx())->load($argv[1]); $s=$w->getSheetByName("Anggaran"); $s->setCellValue("A2","operasional")->setCellValue("B2",$argv[2])->setCellValue("G2",2)->setCellValue("H2",617.28)->setCellValue("J2",1234.56)->setCellValue("V2","2022-03,2022-07"); $s->setCellValue("A3","operasional")->setCellValue("B3",$argv[2]." kedua")->setCellValue("I3",10); (new PhpOffice\\PhpSpreadsheet\\Writer\\Xlsx($w))->save($argv[1]); $w->disconnectWorksheets();',
        file, name]);
    const invalidFile = info.outputPath('anggaran-import-invalid.xlsx');
    fs.copyFileSync(file, invalidFile);
    execFileSync(process.env.PHP_BINARY || 'php', ['-r',
        'require "vendor/autoload.php"; $w=(new PhpOffice\\PhpSpreadsheet\\Reader\\Xlsx())->load($argv[1]); $s=$w->getSheetByName("Anggaran"); $s->setCellValue("J2",1); $s->setCellValue("A3","invalid-category"); (new PhpOffice\\PhpSpreadsheet\\Writer\\Xlsx($w))->save($argv[1]); $w->disconnectWorksheets();',
        invalidFile]);
    await panel.getByLabel('File anggaran (XLSX, maksimal 5 MB)', { exact: true }).setInputFiles(invalidFile);
    await panel.getByRole('button', { name: 'Periksa pratinjau', exact: true }).click();
    await expect(panel.getByText('2 baris perlu diperbaiki. Tidak ada rincian yang diimpor.', { exact: true })).toBeVisible();
    const errors = panel.getByRole('list', { name: 'Daftar baris bermasalah', exact: true });
    await expect(errors).toContainText('Baris 2: Total rencana bulanan harus sama dengan nominal anggaran.');
    await expect(errors).toContainText('Baris 3: Pilih kategori anggaran yang telah ditetapkan keuangan.');
    await expect(panel.getByRole('button', { name: 'Impor sebagai draf', exact: true })).toHaveCount(0);
    await panel.getByLabel('File anggaran (XLSX, maksimal 5 MB)', { exact: true }).setInputFiles(file);
    await panel.getByRole('button', { name: 'Periksa pratinjau', exact: true }).click();
    await expect(errors).toHaveCount(0);
    await expect(panel.getByText('2 rincian untuk Unit Inbox A', { exact: true })).toBeVisible();
    await expect(panel.getByRole('cell', { name: '1.234,56', exact: true })).toBeVisible();
    await expect(panel.getByText('Pelaksanaan: 2022-03, 2022-07', { exact: true })).toBeVisible();
    const row = page.getByRole('article').filter({ has: page.getByRole('heading', { name, exact: true }) });
    await expect(row).toHaveCount(0);
    await panel.screenshot({ path: info.outputPath('budget-import-preview.png') });
    page.once('dialog', dialog => dialog.accept());
    await panel.getByRole('button', { name: 'Impor sebagai draf', exact: true }).click();
    await expect(row).toContainText('1234.56');
    await expect(row).toContainText('Menunggu pemeriksa independen');
    await expect(panel.getByRole('button', { name: 'Impor sebagai draf', exact: true })).toHaveCount(0);
    const second = page.getByRole('article').filter({ has: page.getByRole('heading', { name: name + ' kedua', exact: true }) });
    await second.getByRole('link', { name: 'Koreksi draf', exact: true }).click();
    const correction = page.locator('form').filter({ has: page.getByRole('heading', { name: 'Koreksi draf anggaran', exact: true }) });
    await expect(correction.getByPlaceholder('Nama anggaran')).toHaveValue(name + ' kedua');
    await correction.getByPlaceholder('Nominal', { exact: true }).fill('11');
    await correction.getByRole('button', { name: 'Simpan koreksi', exact: true }).click();
    await expect(second).toContainText('11.00');
    await expect(second).toContainText('Menunggu pemeriksa independen');
    await switchUser(page, 'inbox-reviewer@example.test');
    await page.goto('/admin/rka-platform-workspace');
    await page.getByRole('combobox', { name: 'Siklus RKA' }).selectOption({ label: 'Siklus Impor Uji — 2022' });
    const task = page.locator('#rka-my-tasks').getByRole('button', { name: 'Tinjau impor', exact: true });
    await task.click();
    const review = page.getByRole('region', { name: 'Review anggaran impor', exact: true });
    await expect(review).toBeVisible();
    await expect(review.getByRole('cell', { name: name + ' · #', exact: false })).toBeVisible();
    await expect(review.getByRole('cell', { name: name + ' kedua · #', exact: false })).toBeVisible();
    await expect(review.getByRole('cell', { name: '1.234,56', exact: true })).toBeVisible();
    await expect(review.getByText('Pelaksanaan: 2022-03, 2022-07', { exact: true })).toBeVisible();
    await review.screenshot({ path: info.outputPath('budget-import-review.png') });
    page.once('dialog', dialog => dialog.accept());
    await review.getByRole('button', { name: /^Setujui \d+ rincian$/ }).click();
    await expect(row).toContainText('Disetujui');
    await expect(review).toHaveCount(0);
    await expect(task).toHaveCount(0);
});

test('planning book reviews approved budget without closing or journal data', async ({ page }, info) => {
    test.setTimeout(120000);
    await login(page, 'plan-owner@example.test');
    await page.goto('/admin/rka-platform-workspace');
    await expect(page.getByRole('combobox', { name: 'Siklus RKA' }).locator('option:checked')).toHaveText('RKA Perencanaan Uji — 2037');
    const cashSummary = page.locator('summary').filter({ hasText: /^Asumsi proyeksi kas \(opsional\)$/ });
    await expect(cashSummary).toBeVisible();
    const cashPanel = cashSummary.locator('..');
    await expect(cashPanel.getByRole('button', { name: 'Simpan Asumsi Kas', exact: true })).not.toBeVisible();
    await cashSummary.click();
    await cashPanel.getByRole('checkbox', { name: /Konfirmasi bahwa jadwal anggaran/ }).check();
    await cashPanel.getByRole('textbox', { name: 'Saldo awal kas', exact: true }).fill('100.00');
    await cashPanel.getByRole('textbox', { name: 'Referensi saldo awal', exact: true }).fill('Saldo awal uji 1 Januari');
    const additional = cashPanel.locator('summary').filter({ hasText: /^Arus kas tambahan/ });
    await additional.click();
    const additionalPanel = additional.locator('..');
    while (await additionalPanel.getByRole('button', { name: 'Hapus rincian 1', exact: true }).count()) {
        const count = await additionalPanel.getByRole('button', { name: /^Hapus rincian/ }).count();
        await additionalPanel.getByRole('button', { name: 'Hapus rincian 1', exact: true }).click();
        await expect(additionalPanel.getByRole('button', { name: /^Hapus rincian/ })).toHaveCount(count - 1);
    }
    await additionalPanel.getByRole('button', { name: 'Tambah arus kas', exact: true }).click();
    await additionalPanel.getByRole('combobox', { name: 'Jenis arus tambahan 1', exact: true }).selectOption('receivable');
    await additionalPanel.getByRole('combobox', { name: 'Bulan arus tambahan 1', exact: true }).selectOption('2037-01');
    await additionalPanel.getByRole('textbox', { name: 'Nominal arus tambahan 1', exact: true }).fill('50.00');
    await additionalPanel.getByRole('textbox', { name: 'Referensi arus tambahan 1', exact: true }).fill('Piutang awal uji');
    await additionalPanel.getByRole('button', { name: 'Tambah arus kas', exact: true }).click();
    await additionalPanel.getByRole('combobox', { name: 'Jenis arus tambahan 2', exact: true }).selectOption('payable');
    await additionalPanel.getByRole('combobox', { name: 'Bulan arus tambahan 2', exact: true }).selectOption('2037-02');
    await additionalPanel.getByRole('textbox', { name: 'Nominal arus tambahan 2', exact: true }).fill('20.00');
    await additionalPanel.getByRole('textbox', { name: 'Referensi arus tambahan 2', exact: true }).fill('Utang awal uji');
    await additionalPanel.getByRole('button', { name: 'Tambah arus kas', exact: true }).click();
    await additionalPanel.getByRole('button', { name: 'Hapus rincian 3', exact: true }).click();
    await expect(additionalPanel.getByRole('button', { name: /^Hapus rincian/ })).toHaveCount(2);
    await cashPanel.getByRole('button', { name: 'Simpan Asumsi Kas', exact: true }).click();
    await expect(page.getByText('Asumsi proyeksi kas disimpan.', { exact: true })).toBeVisible();
    await expect(additionalPanel.getByRole('textbox', { name: 'Referensi arus tambahan 1', exact: true })).toHaveValue('Piutang awal uji');
    await expect(additionalPanel.getByRole('textbox', { name: 'Referensi arus tambahan 2', exact: true })).toHaveValue('Utang awal uji');
    await cashPanel.screenshot({ path: info.outputPath('planning-cash-settings.png') });
    await cashSummary.click();
    // Standard path requires neither a selected template nor a manually typed title.
    const standard = page.locator('[aria-label="Buku RKA standar"]');
    const openStandard = standard.getByRole('button', { name: 'Buka atau buat draf standar', exact: true });
    await expect(openStandard).toBeVisible();
    await openStandard.click();
    const standardWorkspace = page.locator('#rka-book-workflow');
    const standardDraft = standardWorkspace.getByRole('button', { name: 'Buku RKA 2037 · Perencanaan · Draf', exact: true });
    await expect(standardDraft).toHaveCount(1);
    await expect(standardWorkspace.getByRole('button', { name: 'Pendahuluan dan arah kebijakan', exact: true })).toBeVisible();
    await expect(standardWorkspace.getByRole('button', { name: 'Validasi Anggaran Perencanaan', exact: true })).toBeVisible();
    await openStandard.click();
    await expect(standardDraft).toHaveCount(1);
    await expect(standardWorkspace.getByRole('link', { name: 'Unduh draf PDF', exact: true })).toBeVisible();
    await standard.screenshot({ path: info.outputPath('standard-book-entry.png') });
    // Existing custom template path remains available and independently testable.
    const template = page.locator('summary').filter({ hasText: /^Template Buku RKA Dinamis$/ });
    await template.click();
    const form = template.locator('..').locator('form').filter({ has: page.getByRole('heading', { name: 'Buku RKA dari Template', exact: true }) });
    await form.getByRole('combobox', { name: 'Template buku', exact: true }).selectOption({ label: 'Template Perencanaan Uji (v1)' });
    await expect(form.getByRole('combobox', { name: 'Jenis dokumen' })).toHaveValue('planning');
    const title = 'Buku RKA uji ' + info.project.name + '-' + info.retry;
    await form.getByPlaceholder('Judul buku').fill(title);
    await form.getByRole('button', { name: 'Buat Buku', exact: true }).click();
    const workspace = page.locator('#rka-book-workflow');
    await expect(workspace.getByText('Pratinjau RKA perencanaan', { exact: true })).toBeVisible();
    await expect(workspace.getByText('Surplus sebelum investasi', { exact: true }).locator('..').locator('dd')).toHaveText('749,50');
    const editorTask = page.locator('#rka-my-tasks').getByText(title + ' · Pengantar', { exact: true }).locator('../..');
    await editorTask.getByRole('button', { name: 'Buka bagian buku', exact: true }).click();
    await expect(workspace.getByRole('button', { name: 'Pengantar', exact: true }).locator('..')).toBeFocused();
    await workspace.getByPlaceholder('Narasi bagian buku').fill('Narasi kegiatan untuk pengujian.');
    await workspace.getByRole('button', { name: 'Ajukan Review Bagian', exact: true }).click();
    const previewDownload = page.waitForEvent('download');
    await workspace.getByRole('link', { name: 'Unduh draf XLSX', exact: true }).click();
    const draftFile = await previewDownload;
    expect(draftFile.suggestedFilename()).toMatch(/^DRAF-rka-.*\.xlsx$/);
    await draftFile.saveAs(info.outputPath('draft-rka.xlsx'));
    await switchUser(page, 'plan-reviewer@example.test');
    await page.goto('/admin/rka-platform-workspace');
    await expect(page.getByRole('combobox', { name: 'Siklus RKA' }).locator('option:checked')).toHaveText('RKA Perencanaan Uji — 2037');
    await expect(page.getByRole('button', { name: 'Buka atau buat draf standar', exact: true })).toHaveCount(0);
    const reviewTask = page.locator('#rka-my-tasks').getByText(title + ' · Rekap Anggaran Organisasi', { exact: true }).locator('../..');
    await reviewTask.getByRole('button', { name: 'Buka bagian buku', exact: true }).click();
    await expect(workspace.getByRole('button', { name: 'Rekap Anggaran Organisasi', exact: true }).locator('..')).toBeFocused();
    await expect(workspace.getByText('Surplus/(Defisit) sebelum investasi', { exact: true })).toBeVisible();
    await expect(workspace.getByRole('heading', { name: 'Pendapatan per komponen', exact: true })).toBeVisible();
    await expect(workspace.getByRole('heading', { name: 'Perbandingan anggaran 2036 dengan 2037', exact: true })).toBeVisible();
    const historical = workspace.locator('[aria-label="Isi bagian otomatis"]').locator('table').filter({ has: page.getByText('Perubahan (%)', { exact: true }) });
    const income = historical.getByRole('row').filter({ has: page.getByText('Pendapatan', { exact: true }) });
    await expect(income).toContainText('800,00');
    await expect(income).toContainText('1.000,00');
    await expect(income).toContainText('25,00');
    await historical.screenshot({ path: info.outputPath('planning-history.png') });
    await expect(workspace.getByText('Siklus belum closing atau telah dibuka kembali', { exact: true })).toBeVisible();
    await expect(page.locator('summary').filter({ hasText: /^Asumsi proyeksi kas/ })).toHaveCount(0);
    await expect(workspace.getByText('Proyeksi saldo akhir kas: 879,50 · 1 bulan saldo negatif (skenario anggaran).', { exact: true })).toBeVisible();
    const activitySummary = workspace.locator('summary').filter({ hasText: /^Timeline program kerja · 1 rincian terjadwal$/ });
    await expect(activitySummary).toBeVisible();
    await activitySummary.click();
    const activityTable = activitySummary.locator('..').getByRole('table');
    await expect(activityTable.getByRole('cell', { name: '2037-03, 2037-07', exact: true })).toBeVisible();
    await expect(activityTable).toContainText('Kegiatan uji');
    await activitySummary.click();
    await expect(workspace.getByRole('heading', { name: 'Proyeksi kas bulanan berbasis anggaran', exact: true })).toBeVisible();
    const cashTable = workspace.locator('[aria-label="Isi bagian otomatis"]').locator('table').filter({ has: page.getByRole('columnheader', { name: 'Saldo akhir', exact: true }) });
    const january = cashTable.getByRole('row').filter({ has: page.getByRole('cell', { name: '2037-01', exact: true }) });
    await expect(january).toContainText('-100,50');
    const february = cashTable.getByRole('row').filter({ has: page.getByRole('cell', { name: '2037-02', exact: true }) });
    await expect(february).toContainText('879,50');
    await expect(workspace.getByRole('heading', { name: 'Komponen arus kas bulanan', exact: true })).toBeVisible();
    await expect(workspace.getByRole('heading', { name: 'Rincian arus kas di luar anggaran langsung', exact: true })).toBeVisible();
    await expect(workspace.getByRole('cell', { name: 'Piutang awal uji', exact: true })).toBeVisible();
    await expect(workspace.getByRole('cell', { name: 'Utang awal uji', exact: true })).toBeVisible();
    await cashTable.screenshot({ path: info.outputPath('planning-cash-review.png') });
    const viewport = page.viewportSize();
    const approval = workspace.getByRole('button', { name: 'Pengantar', exact: true }).locator('..').getByRole('button', { name: 'Setujui', exact: true });
    const box = await approval.boundingBox();
    expect(box.x).toBeGreaterThanOrEqual(0);
    expect(box.x + box.width).toBeLessThanOrEqual(viewport.width + 1);
    await workspace.getByRole('button', { name: 'Ringkasan Anggaran per Unit', exact: true }).click();
    const narrativeSummary = workspace.locator('summary').filter({ hasText: /^Narasi unit terverifikasi \(1\)$/ });
    await expect(narrativeSummary).toBeVisible();
    await narrativeSummary.click();
    const narrativePanel = narrativeSummary.locator('..');
    await expect(narrativePanel.getByText('Narasi program unit terverifikasi untuk pengujian.', { exact: true })).toBeVisible();
    await expect(narrativePanel.getByText('Program unit untuk siklus ini', { exact: true })).toBeVisible();
    await expect(narrativePanel.getByText(/PROGRAM-UJI · pertanyaan #/)).toBeVisible();
    await expect(narrativePanel).not.toContainText('Jawaban mentah khusus pengujian');
    await expect(narrativePanel).not.toContainText('Narasi belum terverifikasi khusus pengujian');
    await narrativePanel.screenshot({ path: info.outputPath('verified-unit-narrative.png') });
    await narrativeSummary.click();
    const ratios = workspace.locator('[aria-label="Isi bagian otomatis"]').locator('table').filter({ has: page.getByText('Beban tanpa investasi / pendapatan (%)', { exact: true }) });
    await expect(ratios).toContainText('25,05');
    await expect(ratios).toContainText('74,95');
    await ratios.screenshot({ path: info.outputPath('planning-catalog-ratios.png') });
    const unitSummary = workspace.locator('summary').filter({ hasText: /^Perbandingan anggaran per unit 2036 dengan 2037/ });
    await expect(unitSummary).toBeVisible();
    const unitPanel = unitSummary.locator('..');
    await expect(unitPanel.locator('table')).not.toBeVisible();
    await unitSummary.click();
    const unitIncome = unitPanel.getByRole('row').filter({ has: page.getByRole('cell', { name: 'Pendapatan', exact: true }) });
    await expect(unitIncome).toContainText('PLAN · Unit Perencanaan');
    await expect(unitIncome).toContainText('800,00');
    await expect(unitIncome).toContainText('1.000,00');
    await expect(unitIncome).toContainText('25,00');
    const categorySummary = workspace.locator('summary').filter({ hasText: /^Perbandingan kategori dan unit 2036 dengan 2037/ });
    await categorySummary.click();
    const categoryPanel = categorySummary.locator('..');
    const categoryRow = categoryPanel.getByRole('row').filter({ has: page.getByRole('cell', { name: 'Subtotal organisasi', exact: true }) })
        .filter({ has: page.getByRole('cell', { name: 'Beban · EXPENSE', exact: true }) });
    await expect(categoryRow).toContainText('200,00');
    await expect(categoryRow).toContainText('250,50');
    await expect(categoryRow).toContainText('25,25');
    await categoryPanel.screenshot({ path: info.outputPath('planning-history-category.png') });
    await workspace.getByRole('button', { name: 'Rekap Anggaran Organisasi', exact: true }).click();
    await workspace.screenshot({ path: info.outputPath('planning-book-review.png') });
    for (const heading of ['Pengantar','Ringkasan Anggaran per Unit','Rekap Anggaran Organisasi','Sharing Budget']) {
        const section = workspace.getByRole('button', { name: heading, exact: true }).locator('..');
        await section.getByRole('button', { name: 'Setujui', exact: true }).click();
        await expect(section.getByText('approved', { exact: true })).toBeVisible();
    }
    await expect(workspace.getByRole('button', { name: 'Setujui', exact: true })).toHaveCount(0);
    await expect(reviewTask).toHaveCount(0);
    await expect(page.locator('#rka-my-tasks').getByRole('button', { name: 'Buka penerbitan', exact: true })).toHaveCount(0);
    await expect(workspace.getByText('Penerbitan resmi belum diaktifkan oleh pengelola sistem.', { exact: true })).toBeVisible();
    await expect(workspace.getByRole('button', { name: 'Terbitkan RKA Perencanaan', exact: true })).toHaveCount(0);
});

test('narrative handoff goes from invitation to verified synthesis without administrator account', async ({ page }, info) => {
    test.setTimeout(120000);
    const suffix = info.project.name + '-' + info.retry;
    const prompt = 'Kontribusi ' + suffix + ': jelaskan rencana kegiatan, sasaran, jadwal pelaksanaan, dan sumber data yang dapat diperiksa. Akhir pertanyaan lengkap.';
    const work = page.locator('#rka-question-work');
    const tasks = page.locator('#rka-my-tasks');
    const task = (title) => tasks.getByText(title, { exact: true }).locator('../..').filter({ hasText: 'Kontribusi ' + suffix + ':' });
    const answer = 'Rencana program dari kontributor ' + suffix;
    const synthesis = 'Narasi terverifikasi ' + suffix;
    await login(page, 'narrative-contributor@example.test');
    await page.goto('/admin/rka-platform-workspace');
    await task('Tanggapi undangan kontribusi').getByRole('button', { name: 'Terima undangan', exact: true }).click();
    await expect(work).toBeFocused();
    await expect(work.getByLabel('Pertanyaan terpilih', { exact: true })).toHaveText(prompt);
    await expect(work.getByRole('button', { name: 'Ajukan Sintesis', exact: true })).toHaveCount(0);
    await work.getByPlaceholder('Berikan jawaban berdasarkan fakta dan sumber.').fill(answer);
    await work.getByRole('button', { name: 'Kirim Jawaban', exact: true }).click();
    await expect(work.getByText('Jawaban saya (revisi 1)', { exact: true })).toBeVisible();
    await expect(task('Isi jawaban yang ditugaskan')).toHaveCount(0);
    await switchUser(page, 'narrative-owner@example.test');
    await page.goto('/admin/rka-platform-workspace');
    await task('Tinjau draf sintesis').getByRole('button', { name: 'Buka tugas', exact: true }).click();
    await expect(work).toBeFocused();
    await expect(work.getByLabel('Pertanyaan terpilih', { exact: true })).toHaveText(prompt);
    await expect(work.locator('#rka-synthesis-text')).toHaveValue(new RegExp(answer));
    await work.locator('#rka-synthesis-text').fill(synthesis);
    await work.getByRole('button', { name: 'Ajukan Sintesis', exact: true }).click();
    await expect(work.getByText(synthesis, { exact: true })).toBeVisible();
    await expect(task('Tinjau draf sintesis')).toHaveCount(0);
    await switchUser(page, 'narrative-reviewer@example.test');
    await page.goto('/admin/rka-platform-workspace');
    await task('Periksa sintesis narasi').getByRole('button', { name: 'Buka tugas', exact: true }).click();
    await expect(work).toBeFocused();
    await expect(work.getByText(synthesis, { exact: true })).toBeVisible();
    await expect(work.getByRole('button', { name: 'Ajukan Sintesis', exact: true })).toHaveCount(0);
    await work.getByRole('button', { name: 'Verifikasi (jika berwenang)', exact: true }).click();
    await expect(work.getByText('verified', { exact: true })).toBeVisible();
    await expect(task('Periksa sintesis narasi')).toHaveCount(0);
    await expect(work.getByRole('button', { name: 'Verifikasi (jika berwenang)', exact: true })).toHaveCount(0);
    await work.screenshot({ path: info.outputPath('narrative-handoff-verified.png') });
});

test('financial handoff opens exact mapping reconciliation and closing decisions', async ({ page }, info) => {
    test.setTimeout(120000);
    const suffix = info.project.name + '-' + info.retry;
    const year = 2045 + ['desktop-0','desktop-1','mobile-0','mobile-1'].indexOf(suffix);
    const tasks = page.locator('#rka-my-tasks');
    const selectCycle = async () => {
        await page.goto('/admin/rka-platform-workspace');
        const cycle = page.getByRole('combobox', { name: 'Siklus RKA' });
        const value = await cycle.locator('option').filter({ hasText: 'Handoff ' + suffix + ' — ' + year }).getAttribute('value');
        await cycle.selectOption(value);
        // The native select changes before Livewire has rendered the new cycle.
        await expect(page.locator('#rka-cycle-context')).toHaveAttribute('data-cycle-id', value);
        await expect(tasks).not.toHaveAttribute('inert', '');
    };
    const openTask = async (name) => {
        const link = tasks.getByRole('link', { name, exact: true });
        await expect(link).toBeVisible();
        const target = page.locator(await link.getAttribute('href'));
        await link.click();
        await expect(target).toBeFocused();
        await expect(target).toBeInViewport();
        return target;
    };
    await login(page, 'handoff-finance-checker@example.test');
    await selectCycle();
    const batch = await openTask('Tinjau sumber jurnal');
    await expect(batch).toContainText('handoff');
    await expect(batch).toContainText('staged');
    await batch.getByRole('button', { name: 'Verifikasi Sumber', exact: true }).click();
    await expect(tasks.getByRole('link', { name: 'Tinjau sumber jurnal' })).toHaveCount(0);
    const mapping = await openTask('Tinjau mapping');
    await expect(mapping).toContainText('handoff / REV');
    await mapping.getByRole('button', { name: 'Sahkan', exact: true }).click();
    await expect(mapping).toContainText('Disahkan');
    await expect(tasks.getByRole('link', { name: 'Tinjau mapping' })).toHaveCount(0);
    await switchUser(page, 'handoff-finance-maker@example.test');
    await selectCycle();
    const recon = await openTask('Tinjau rekonsiliasi');
    await recon.getByRole('button', { name: 'Sahkan Rekonsiliasi' }).click();
    await expect(recon).toContainText('verified');
    await expect(tasks.getByRole('link', { name: 'Tinjau rekonsiliasi' })).toHaveCount(0);
    await page.getByRole('button', { name: 'Lihat Monev anggaran', exact: true }).click();
    const monev = page.getByRole('region', { name: 'Monitoring dan evaluasi anggaran', exact: true });
    await expect(monev).toContainText('Rekonsiliasi terverifikasi');
    await expect(monev).toContainText('Unit Keuangan Handoff');
    await page.getByRole('button', { name: 'Tutup Monev', exact: true }).click();
    await page.getByText('Closing, Pembukaan Kembali dan Persetujuan', { exact: true }).click();
    await page.getByPlaceholder('Alasan dan dasar pengajuan minimal 10 karakter').fill('Closing handoff pengujian');
    await page.getByRole('button', { name: 'Ajukan Closing Siklus' }).click();
    await expect(page.getByText('Closing handoff pengujian', { exact: true })).toBeVisible();
    await switchUser(page, 'handoff-close-reviewer@example.test');
    await selectCycle();
    const decision = await openTask('Buka keputusan');
    await expect(page.locator('#rka-finance-workflow')).toHaveCount(0);
    await expect(page.locator('#rka-monev-panel')).toHaveCount(0);
    await expect(page.getByPlaceholder('Alasan dan dasar pengajuan minimal 10 karakter')).toHaveCount(0);
    await decision.getByRole('button', { name: 'Setujui', exact: true }).click();
    await expect(tasks.getByRole('link', { name: 'Buka keputusan' })).toHaveCount(0);
    await switchUser(page, 'handoff-close-owner@example.test');
    await selectCycle();
    const finalDecision = await openTask('Buka keputusan');
    await finalDecision.getByRole('button', { name: 'Setujui', exact: true }).click();
    await expect(finalDecision).toContainText('approved');
    await expect(tasks.getByRole('link', { name: 'Buka keputusan' })).toHaveCount(0);
    await finalDecision.screenshot({ path: info.outputPath('finance-handoff-closed.png') });
    await page.getByRole('button', { name: 'Lihat Monev anggaran', exact: true }).click();
    await expect(monev).toContainText('Snapshot closing');
    await expect(monev).toContainText('Unit Keuangan Handoff');
});

test('finance sees global salary but other category rows remain scoped and read only', async ({ page }) => {
    await login(page, 'finance@example.test');
    await rkaCategory(page, 'Gaji');
    await expect(page.getByText('Gaji Unit Uji B', { exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Tambah RKA', exact: true })).toHaveCount(0);
    await expect(page.getByRole('button', { name: /^Mode:/ })).toHaveCount(0);
    await expect(page.getByRole('button', { name: /^(Ubah|Edit|Hapus|Duplikat)$/ })).toHaveCount(0);
    await categoryFilter(page, 'Investasi');
    await page.getByRole('searchbox', { name: 'Cari', exact: true }).fill('Rincian');
    await expect(page.getByText('Rincian Unit Uji A', { exact: true })).toBeVisible();
    await expect(page.getByText('Rincian Unit Uji B', { exact: true })).toHaveCount(0);
    expect((await page.goto(routes().RkaCategoryResource)).status()).toBe(403);
});
