<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Models\User;
use App\Models\Role;
use App\Support\StandardPermissions;
use Database\Seeders\DemoSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class InstallRka extends Command
{
    protected $signature = 'rka:install {--name= : Nama administrator} {--email= : Email administrator}
        {--demo : Isi data demo lengkap pada database non-produksi yang kosong}';

    protected $description = 'Siapkan pengaturan, superadmin, dan opsional data demo untuk UAT';

    public function handle(DemoSeeder $seeder): int
    {
        $demo = (bool)$this->option('demo');
        if ($demo && !DemoSeeder::allowed()) {
            $this->error('Data demo hanya diizinkan di environment local, testing, atau staging terisolasi.');
            return self::FAILURE;
        }

        $name = $this->option('name') ?: $this->ask('Nama administrator');
        $email = $this->option('email') ?: $this->ask('Email administrator');
        $validator = Validator::make(compact('name', 'email'), [
            'name' => ['required', 'string', 'max:255'], 'email' => ['required', 'email', 'max:255'],
        ]);
        if ($validator->fails()) {
            $this->error($validator->errors()->first());
            return self::FAILURE;
        }
        $name = trim($name);
        $email = trim($email);
        $existing = User::where('email', $email)->first();
        if ($existing && !$existing->hasRole('superadmin')) {
            $this->error('Email sudah digunakan. Perintah ini tidak menaikkan hak akses akun existing.');
            return self::FAILURE;
        }

        // Preserve the original scripted install behavior. The plain interactive
        // command offers demo data only outside production, defaulting to no.
        if (!$demo && DemoSeeder::allowed() && !$this->option('name') &&
            !$this->option('email') && $this->input->isInteractive()) {
            $demo = $this->confirm('Isi data demo lengkap untuk UAT? (database demo terpisah)', false);
        }

        try {
            $seed = $demo && $seeder->needsSeed($existing?->id);
            if ($demo && !$seed && !$existing) {
                $this->error('Data demo sudah tersedia. Gunakan email administrator yang sudah terdaftar.');
                return self::FAILURE;
            }
            if ($seed && str_ends_with(strtolower($email), DemoSeeder::DOMAIN)) {
                $this->error('Gunakan email administrator di luar domain akun demo.');
                return self::FAILURE;
            }

            $password = $existing ? null : $this->password('Kata sandi administrator (minimal 12 karakter)');
            if (!$existing && $password === null) return self::FAILURE;
            $demoPassword = $seed ? $this->password('Kata sandi bersama akun demo (minimal 12 karakter)') : null;
            if ($seed && $demoPassword === null) return self::FAILURE;

            DB::transaction(function () use ($seeder, $seed, $existing, $name, $email, $password, $demoPassword) {
                Setting::initializeDefaults();
                StandardPermissions::sync();
                $admin = $existing;
                if (!$admin) {
                    $role = Role::findOrCreate('superadmin', config('filament.auth.guard', 'web'));
                    $admin = User::create(['name'=>$name,'email'=>$email,'password'=>Hash::make($password)]);
                    $admin->assignRole($role);
                }
                if ($seed) $seeder->run((int)$admin->id, $demoPassword);
            });
        } catch (ValidationException $e) {
            $this->error(collect($e->errors())->flatten()->first() ?? 'Instalasi tidak dapat dilanjutkan.');
            return self::FAILURE;
        }

        if ($existing) $this->info('Administrator dan pengaturan sudah tersedia; akun tidak diubah.');
        else $this->info('Administrator siap. Masuk melalui /'.trim(config('filament.path', 'admin'), '/').'/login.');
        if ($seed) {
            $this->info('Data demo sintetis siap. Gunakan kata sandi demo yang Anda pilih.');
            $this->table(['Role / akun demo','Email'], [
                ['Pemilik','owner'.DemoSeeder::DOMAIN], ['Admin organisasi','admin'.DemoSeeder::DOMAIN],
                ['Penyusun keuangan','finance'.DemoSeeder::DOMAIN], ['Pemeriksa keuangan','finance-review'.DemoSeeder::DOMAIN],
                ['Pemeriksa narasi','reviewer'.DemoSeeder::DOMAIN], ['Editor','editor'.DemoSeeder::DOMAIN],
                ['Penerbit','publisher'.DemoSeeder::DOMAIN], ['Kontributor','contributor'.DemoSeeder::DOMAIN],
                ...array_map(fn ($unit) => ['Penanggung jawab '.strtoupper($unit),'unit-'.$unit.DemoSeeder::DOMAIN],
                    ['yayasan','tk','sd','smp','sma','univ']),
            ]);
        } elseif ($demo) {
            $this->info('Data demo sudah tersedia; tidak dibuat ulang dan tidak direset.');
        }

        return self::SUCCESS;
    }

    private function password(string $prompt): ?string
    {
        $password = $this->secret($prompt);
        $confirmation = $this->secret('Ulangi kata sandi');
        if (!is_string($password) || mb_strlen($password) < 12 || $password !== $confirmation) {
            $this->error('Kata sandi harus cocok dan minimal 12 karakter.');
            return null;
        }
        return $password;
    }
}
