<?php

// Fitur: Manajemen proyek
// connect with ../../Http/Controllers/AgentIdeController.php, ../../Http/Controllers/AuthController.php
// connect with ../../database/migrations/2026_12_08_000000_create_project_members_table.php, ../../database/migrations/2026_11_14_000000_create_harness_tables.php
// connect with ../../routes/web.php, ../../resources/js/pages/Projects.vue, ../../Http/Controllers/SiteController.php
// connect with ./FileExplorerService.php, ./TerminalService.php, ../Harness/Repository.php

namespace App\Services\AgentIde;

use App\Services\Harness\Repository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Inertia\Inertia;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use ZipArchive;

class Projects
{
    private const ROLE_OWNER = 'owner';
    private const ROLE_MEMBER = 'member';
    private const ALLOWED_TEMPLATES = ['php', 'html', 'python', 'node'];
    private const EXPORT_IGNORED_DIRS = ['.git', 'vendor', 'node_modules', '.gemini', 'storage'];
    private const MAX_EXPORT_FILES = 2000;
    private const MAX_EXPORT_BYTES = 52428800;

    public function __construct(private Repository $repo) {}

    /** Akar folder tempat proyek baru (dibuat dari UI) disimpan. */
    public function projectsRoot(): string
    {
        $root = base_path('project-workspaces');
        File::ensureDirectoryExists($root);

        return $root;
    }

    public function current(): ?object
    {
        $id = request()->query('project', 'ide');
        if ($id === 'ide') {
            return null;
        }
        abort_unless(is_string($id) && ctype_digit($id), 404);
        $space = $this->accessibleWorkspace($id);
        abort_unless($space, 404);
        return $space;
    }

    /** Ambil workspace hanya bila pengguna aktif pemiliknya atau anggota. */
    public function accessibleWorkspace(int|string $id): ?object
    {
        $uid = request()->user()->id;

        return DB::table('workspaces')
            ->where('workspaces.id', $id)
            ->where(function ($q) use ($uid) {
                $q->where('workspaces.user_id', $uid)
                    ->orWhereIn(
                        'workspaces.id',
                        DB::table('project_members')->where('user_id', $uid)->select('workspace_id')
                    );
            })
            ->first();
    }

    /** Ambil workspace milik pengguna aktif; selain pemilik dihentikan dengan 403. */
    public function ownedWorkspace(int|string $id): object
    {
        abort_unless(ctype_digit((string) $id), 404);
        $space = DB::table('workspaces')->find($id);
        abort_unless($space, 404);
        abort_unless($space->user_id === request()->user()->id, 403);
        return $space;
    }

    public function reason(string $path, ?string $image): ?string
    {
        if (!is_dir($path)) {
            return 'Folder belum tersedia.';
        }
        if (\App\Services\Harness\FolderWorkspace::matches($path)) {
            if (!is_readable($path) || !is_writable($path)) {
                return 'Folder IDE tidak dapat dibaca atau ditulis.';
            }
            try {
                $this->repo->git($path, ['--version']);
            } catch (\RuntimeException $e) {
                \Illuminate\Support\Facades\Log::warning('Git probe failed in Projects::reason', [
                    'path' => $path,
                    'error' => $e->getMessage(),
                ]);
                return 'Git tidak dapat dijalankan oleh Laravel.';
            }
            if (config('services.ide_runner_optional')) {
                return null;
            }
            if (!$image) {
                return 'Runner belum dikonfigurasi. Isi IDE_RUNNER_IMAGE dengan image tes proyek.';
            }
            $probe = new \Symfony\Component\Process\Process(['docker','image','inspect','--format','{{.Id}}',$image]);
            try {
                if ($probe->setTimeout(5)->run() === 0) {
                    return null;
                }
            } catch (\RuntimeException) {
            }
            return 'Runner Docker tidak tersedia. Periksa Docker dan image tes proyek.';
        }
        try {
            $root = trim($this->repo->git($path, ['rev-parse','--show-toplevel']));
        } catch (\RuntimeException) {
            return 'Inisialisasi repository Git di folder ini untuk memakai Agent.';
        }
        if (realpath($root) !== realpath($path)) {
            return 'Folder ini subfolder Git. Pilih repo induk yang sudah didaftarkan secara eksplisit.';
        }
        try {
            $this->repo->git($path, ['rev-parse','--verify','HEAD']);
        } catch (\RuntimeException) {
            return 'Folder ini belum memiliki commit awal.';
        }
        if (trim($this->repo->git($path, ['status','--porcelain'])) !== '') {
            return 'Simpan dan commit perubahan lokal sebelum memulai tugas.';
        }
        return $image ? null : 'Konfigurasikan image runner dengan harness:register atau IDE_RUNNER_IMAGE.';
    }

    public function listing(): array
    {
        $folder = base_path('folder-generated');
        File::ensureDirectoryExists($folder);
        $uid = request()->user()->id;
        $default = ['id' => 'ide','name' => 'Folder IDE (folder-generated)','workspace' => null,'role' => self::ROLE_OWNER,'owner_name' => null];
        $rows = DB::table('workspaces')
            ->join('users', 'users.id', '=', 'workspaces.user_id')
            ->where(function ($q) use ($uid) {
                $q->where('workspaces.user_id', $uid)
                    ->orWhereIn(
                        'workspaces.id',
                        DB::table('project_members')->where('user_id', $uid)->select('workspace_id')
                    );
            })
            ->orderBy('workspaces.name')
            ->get(['workspaces.id', 'workspaces.user_id', 'workspaces.name', 'workspaces.path', 'workspaces.image', 'users.name as owner_name']);
        $others = [];
        foreach ($rows as $space) {
            $reason = $this->reason($space->path, $space->image);
            if (realpath($folder) && realpath($folder) === realpath($space->path)) {
                $default['workspace'] = $space->id;
                $default['reason'] = $this->reason($folder, config('services.ide_runner_image'));
            } else {
                $owned = $space->user_id === $uid;
                $others[] = [
                    'id' => (string) $space->id,
                    'name' => $space->name,
                    'workspace' => $space->id,
                    'reason' => $reason,
                    'role' => $owned ? self::ROLE_OWNER : self::ROLE_MEMBER,
                    'owner_name' => $owned ? null : $space->owner_name,
                ];
            }
        }
        if (!array_key_exists('reason', $default)) {
            $default['reason'] = $this->reason($folder, config('services.ide_runner_image'));
        }
        return [$default, ...$others];
    }

    public function prepare()
    {
        return response()->json(['workspace' => $this->folderWorkspace()]);
    }

    public function folderWorkspace(): int
    {
        $path = realpath(base_path('folder-generated'));
        $image = config('services.ide_runner_image') ?: 'none';
        $reason = $this->reason($path ?: '', $image);
        abort_if($reason !== null, 422, $reason ?? '');
        return DB::transaction(function () use ($path, $image) {
            $owner = request()->user()->id;
            DB::table('users')->where('id', $owner)->lockForUpdate()->first();
            foreach (DB::table('workspaces')->where('user_id', $owner)->get() as $space) {
                if (realpath($space->path) === $path) {
                    DB::table('workspaces')->where('id', $space->id)->update(['image' => $image]);
                    return $space->id;
                }
            }
            return DB::table('workspaces')->insertGetId(['user_id' => $owner, 'path' => $path, 'name' => basename($path), 'image' => $image]);
        });
    }

    /** Halaman daftar proyek (pemilik + dibagikan). */
    public function index()
    {
        return Inertia::render('Projects', [
            'projects' => $this->listing(),
        ]);
    }

    /** Buat proyek baru: folder di project-workspaces/ + repo Git + baris workspaces. */
    public function create()
    {
        $name = trim((string) request()->input('name', ''));
        abort_if($name === '', 422, 'Nama proyek wajib diisi.');
        abort_if(mb_strlen($name) > 60, 422, 'Nama proyek maksimal 60 karakter.');

        $template = strtolower(trim((string) request()->input('template', 'php')));
        if ($template === '') {
            $template = 'php';
        }
        abort_unless(in_array($template, self::ALLOWED_TEMPLATES, true), 422, 'Template proyek tidak valid.');

        $slug = Str::slug($name, '-');
        if ($slug === '') {
            $slug = 'proyek-' . bin2hex(random_bytes(3));
        }

        $root = $this->projectsRoot();
        $realRoot = realpath($root);
        abort_unless($realRoot, 422, 'Lokasi proyek tidak valid.');

        $path = $root . DIRECTORY_SEPARATOR . $slug;
        for ($i = 2; file_exists($path); $i++) {
            $path = $root . DIRECTORY_SEPARATOR . $slug . '-' . $i;
        }
        abort_unless(str_starts_with($path, $realRoot . DIRECTORY_SEPARATOR), 422, 'Lokasi proyek tidak valid.');

        $user = request()->user();
        $id = DB::transaction(function () use ($name, $path, $user, $template) {
            File::ensureDirectoryExists($path, 0o777, true);
            @chmod($path, 0o777); // 👈 Set permission folder utama proyek agar bisa ditulis container Docker

            foreach ($this->starterFiles($template, $name) as $relative => $content) {
                $filePath = $path . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
                File::ensureDirectoryExists(dirname($filePath), 0o777, true);
                File::put($filePath, $content);
                @chmod($filePath, 0o777);
            }

            try {
                $this->repo->git($path, ['init', '--initial-branch=main']);
                $this->repo->git($path, ['config', 'core.autocrlf', 'false']);
                $this->repo->git($path, ['-c', 'user.name=' . $user->name, '-c', 'user.email=' . $user->email, 'add', '-A']);
                $this->repo->git($path, ['-c', 'user.name=' . $user->name, '-c', 'user.email=' . $user->email, 'commit', '-m', 'Proyek awal: ' . $name]);
            } catch (\RuntimeException) {
                // Git opsional saat membuat; reason() akan melaporkannya bila diperlukan.
            }
            return DB::table('workspaces')->insertGetId([
                'user_id' => $user->id,
                'path' => $path,
                'name' => $name,
                'image' => config('services.ide_runner_image') ?: 'none',
            ]);
        });

        return response()->json(['success' => true, 'id' => (string) $id, 'name' => $name, 'template' => $template]);
    }

    /** Unduh isi proyek (atau folder IDE standar) sebagai arsip .zip. */
    public function download()
    {
        abort_unless(class_exists(ZipArchive::class), 500, 'Ekstensi PHP zip tidak tersedia di server.');

        $routeWorkspace = request()->route('workspace');
        if ($routeWorkspace !== null) {
            abort_unless(ctype_digit((string) $routeWorkspace), 404);
            $space = $this->accessibleWorkspace($routeWorkspace);
            abort_unless($space, 404);
            $dir = realpath($space->path);
            $label = $space->name;
        } else {
            $space = $this->current();
            if ($space) {
                $dir = realpath($space->path);
                $label = $space->name;
            } else {
                $folder = base_path('folder-generated');
                File::ensureDirectoryExists($folder);
                $dir = realpath($folder);
                $label = 'folder-generated';
            }
        }

        abort_unless($dir && is_dir($dir), 404, 'Folder proyek tidak ditemukan.');

        $exportDir = storage_path('framework/cache/ide-exports');
        File::ensureDirectoryExists($exportDir);
        $zipPath = $exportDir . DIRECTORY_SEPARATOR . 'export-' . bin2hex(random_bytes(8)) . '.zip';

        $zip = new ZipArchive();
        abort_unless($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, 500, 'Gagal membuat arsip ZIP.');

        $filesAdded = 0;
        $totalBytes = 0;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $item */
        foreach ($iterator as $item) {
            if ($item->isLink() || ! $item->isFile()) {
                continue;
            }
            $full = $item->getRealPath();
            if (! $full || ! str_starts_with($full, $dir . DIRECTORY_SEPARATOR)) {
                continue;
            }
            $relative = str_replace('\\', '/', substr($full, strlen($dir) + 1));
            $segments = explode('/', $relative);
            if (array_intersect($segments, self::EXPORT_IGNORED_DIRS) !== []) {
                continue;
            }

            $size = (int) $item->getSize();
            if ($filesAdded >= self::MAX_EXPORT_FILES || ($totalBytes + $size) > self::MAX_EXPORT_BYTES) {
                break;
            }

            $zip->addFile($full, $relative);
            $filesAdded++;
            $totalBytes += $size;
        }

        if ($filesAdded === 0) {
            $zip->addFromString('README.txt', "Proyek {$label} masih kosong.\n");
        }
        $zip->close();

        $filename = (Str::slug($label, '-') ?: 'proyek') . '.zip';

        return response()->download($zipPath, $filename, [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ])->deleteFileAfterSend(true);
    }

    /**
     * @return array<string, string>
     */
    private function starterFiles(string $template, string $name): array
    {
        return match ($template) {
            'html' => $this->starterHtmlFiles($name),
            'python' => $this->starterPythonFiles($name),
            'node' => $this->starterNodeFiles($name),
            default => ['index.php' => $this->starterIndexPhp($name)],
        };
    }

    /**
     * @return array<string, string>
     */
    private function starterHtmlFiles(string $name): array
    {
        $safe = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
        $html = <<<HTML
<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{$safe}</title>
  <link rel="stylesheet" href="style.css">
</head>
<body>
  <main class="card">
    <h1>{$safe}</h1>
    <p>Proyek statis HTML/CSS/JS siap pakai. Klik tombol di bawah untuk menguji JavaScript:</p>
    <button id="counter-btn" type="button">Klik: <span id="count">0</span></button>
  </main>
  <script src="app.js"></script>
</body>
</html>
HTML;

        $css = <<<'CSS'
* {
  box-sizing: border-box;
}

body {
  font-family: system-ui, -apple-system, sans-serif;
  background: #0f172a;
  color: #f8fafc;
  min-height: 100vh;
  margin: 0;
  display: grid;
  place-items: center;
}

.card {
  background: #1e293b;
  border: 1px solid #334155;
  border-radius: 1rem;
  padding: 2rem;
  max-width: 28rem;
  width: 90%;
}

button {
  background: #4f46e5;
  color: #ffffff;
  border: 0;
  border-radius: 0.5rem;
  padding: 0.6rem 1.1rem;
  font-weight: 600;
  cursor: pointer;
}
CSS;

        $js = <<<'JS'
const btn = document.getElementById('counter-btn');
const countEl = document.getElementById('count');
let count = 0;

if (btn && countEl) {
  btn.addEventListener('click', () => {
    count += 1;
    countEl.textContent = String(count);
  });
}
JS;

        return [
            'index.html' => $html . "\n",
            'style.css' => $css . "\n",
            'app.js' => $js . "\n",
        ];
    }

    /**
     * @return array<string, string>
     */
    private function starterPythonFiles(string $name): array
    {
        $py = <<<PY
"""Starter Python untuk proyek: {$name}."""


def hitung_statistik(angka: list[int]) -> dict[str, float]:
    total = sum(angka)
    rata_rata = total / len(angka) if angka else 0.0
    return {"total": total, "rata_rata": rata_rata, "jumlah": len(angka)}


if __name__ == "__main__":
    data = [10, 20, 30, 40, 50]
    hasil = hitung_statistik(data)
    print(f"Proyek {$name}: {hasil}")
PY;

        return [
            'main.py' => $py . "\n",
            'README.md' => "# {$name}\n\nBuka `main.py` lalu klik **Jalankan** untuk mengeksekusi script Python.\n",
        ];
    }

    /**
     * @return array<string, string>
     */
    private function starterNodeFiles(string $name): array
    {
        $js = <<<JS
// Starter Node.js untuk proyek: {$name}
function ringkasAngka(daftar) {
  const total = daftar.reduce((acc, n) => acc + n, 0);
  const rataRata = daftar.length > 0 ? total / daftar.length : 0;
  return { total, rataRata, jumlah: daftar.length };
}

const data = [12, 18, 24, 30];
console.log('Proyek {$name}:', ringkasAngka(data));
JS;

        return [
            'index.js' => $js . "\n",
            'README.md' => "# {$name}\n\nBuka `index.js` lalu klik **Jalankan** untuk mengeksekusi script Node.js.\n",
        ];
    }

    /** Isi index.php awal proyek: halaman sederhana yang langsung berjalan di /site/{id}/. */
    private function starterIndexPhp(string $name): string
    {
        $safe = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
        $template = <<<'PHP'
            <?php
            // Halaman awal proyek. Edit file ini dari IDE, lalu muat ulang situs untuk melihat hasilnya.
            $judul = '__JUDUL__';
            $sekarang = date('d M Y H:i');
            ?>
            <!doctype html>
            <html lang="id">
            <head>
              <meta charset="utf-8">
              <meta name="viewport" content="width=device-width, initial-scale=1">
              <title><?= htmlspecialchars($judul) ?></title>
              <style>
                body { font-family: system-ui, sans-serif; max-width: 40rem; margin: 4rem auto; padding: 0 1rem; line-height: 1.6; color: #111827; }
                code { background: #f3f4f6; padding: 0.1rem 0.35rem; border-radius: 0.25rem; }
              </style>
            </head>
            <body>
              <h1><?= htmlspecialchars($judul) ?></h1>
              <p>Situs ini dikembangkan di dalam PBKK-FP. Ubah file <code>index.php</code> dari IDE, simpan, lalu muat ulang halaman ini.</p>
              <p>Halaman terakhir dimuat: <?= htmlspecialchars($sekarang) ?></p>
            </body>
            </html>
            PHP;

        return str_replace('__JUDUL__', $safe, $template);
    }

    /** Ubah nama proyek (nama di database saja; folder di disk tidak dipindah). */
    public function rename()
    {
        $space = $this->ownedWorkspace(request()->route('workspace'));
        $name = trim((string) request()->input('name', ''));
        abort_if($name === '', 422, 'Nama proyek wajib diisi.');
        abort_if(mb_strlen($name) > 60, 422, 'Nama proyek maksimal 60 karakter.');

        DB::table('workspaces')->where('id', $space->id)->update(['name' => $name]);

        return response()->json(['success' => true, 'name' => $name]);
    }

    /** Hapus proyek beserta riwayat Harness dan folder proyek yang dikelola aplikasi. */
    public function delete()
    {
        $this->ownedWorkspace(request()->route('workspace'));

        [$space, $path, $runIds] = DB::transaction(function () {
            $space = DB::table('workspaces')->where('id', request()->route('workspace'))->lockForUpdate()->first();
            abort_unless($space, 404);
            abort_unless($space->user_id === request()->user()->id, 403);

            $runs = DB::table('agent_runs')->where('workspace_id', $space->id)->lockForUpdate()->get(['id', 'status']);
            $activeRun = $runs->first(fn ($run) => in_array($run->status, ['queued', 'running', 'cancelling', 'deciding'], true));
            abort_if($activeRun, 409, 'Tugas masih berjalan. Batalkan tugasnya terlebih dahulu.');

            $runIds = $runs->pluck('id')->all();
            if ($runIds !== []) {
                DB::table('run_events')->whereIn('agent_run_id', $runIds)->delete();
                DB::table('agent_runs')->whereIn('id', $runIds)->delete();
            }

            DB::table('workspaces')->where('id', $space->id)->delete();

            return [$space, realpath($space->path), $runIds];
        });

        foreach ($runIds as $runId) {
            rescue(fn () => File::deleteDirectory(storage_path('app/private/harness-transcripts/'.$runId)));
            rescue(fn () => $this->repo->discard($space, (int) $runId));
        }

        // Hanya hapus folder yang memang berada di bawah project-workspaces/
        // (mis. folder yang didaftarkan lewat harness:register tidak disentuh).
        $root = realpath($this->projectsRoot());
        if ($root && $path && $path !== $root && str_starts_with($path, $root . DIRECTORY_SEPARATOR)) {
            File::deleteDirectory($path);
        }

        return response()->json(['success' => true]);
    }

    /** Daftar anggota proyek: pemilik + anggota (semua yang punya akses boleh melihat). */
    public function members()
    {
        $space = $this->accessibleWorkspace(request()->route('workspace'));
        abort_unless($space, 404);

        $rows = DB::table('project_members')
            ->join('users', 'users.id', '=', 'project_members.user_id')
            ->where('project_members.workspace_id', $space->id)
            ->orderBy('users.name')
            ->get(['users.id', 'users.name', 'users.email', 'project_members.role']);

        $owner = DB::table('users')->where('id', $space->user_id)->first(['id', 'name', 'email']);
        $list = $owner
            ? [(object) ['id' => $owner->id, 'name' => $owner->name, 'email' => $owner->email, 'role' => self::ROLE_OWNER]]
            : [];

        return response()->json([...$list, ...$rows]);
    }

    /** Bagikan proyek ke pengguna lain berdasarkan email (hanya pemilik). */
    public function share()
    {
        $space = $this->ownedWorkspace(request()->route('workspace'));
        $email = trim((string) request()->input('email', ''));
        abort_if($email === '', 422, 'Email wajib diisi.');

        $user = DB::table('users')->where('email', $email)->first();
        abort_if(!$user, 422, 'Pengguna dengan email tersebut tidak ditemukan.');
        if ($user->id === $space->user_id) {
            return response()->json(['success' => true, 'already' => 'owner']);
        }
        $exists = DB::table('project_members')->where('workspace_id', $space->id)->where('user_id', $user->id)->exists();
        abort_if($exists, 422, 'Pengguna sudah menjadi anggota proyek ini.');

        DB::table('project_members')->insert([
            'workspace_id' => $space->id,
            'user_id' => $user->id,
            'role' => self::ROLE_MEMBER,
        ]);

        return response()->json([
            'success' => true,
            'member' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'role' => self::ROLE_MEMBER],
        ]);
    }

    /** Hapus anggota dari proyek (hanya pemilik). */
    public function unshare()
    {
        $space = $this->ownedWorkspace(request()->route('workspace'));
        $userId = request()->route('user');
        abort_unless(ctype_digit((string) $userId), 404);

        DB::table('project_members')->where('workspace_id', $space->id)->where('user_id', $userId)->delete();

        return response()->json(['success' => true]);
    }
}
