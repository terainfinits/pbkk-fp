# PBKK-FP — Magentic IDE (Agentic Coding Web IDE)

Ruang kerja pemrograman di browser berbasis **Laravel**, **Vue 3**, **Inertia.js**, dan **Monaco Editor**: kelola proyek kolaboratif, edit & lint kode multi-bahasa, jalankan **Coding Agent** secara lokal maupun multi-provider, streaming chat SSE, tinjau *diff* per blok, jalankan terminal/preview terisolasi di Docker, serta bandingkan jawaban beberapa model LLM secara paralel.

- **Website Deploy (Live Demo):** [http://172.188.98.77/](http://172.188.98.77/)
- **Panduan Coding Harness:** [docs/HARNESS.md](docs/HARNESS.md)
- **Peta Fitur & Struktur File:** [PETA_FITUR.md](PETA_FITUR.md)

---

## Pembagian Tugas Anggota Kelompok

Kontribusi seluruh anggota tercatat langsung pada riwayat commit repositori GitHub ini:

| No | Nama Anggota | Akun GitHub / Git | NRP | Peran & Tanggung Jawab Utama |
|---|---|---|---|---|
| 1 | **Willy D. Nugraha** | `terainfinits` / `w` | `5025241090` | **Project Lead, Agentic Harness Core & UI/UX** — Inisialisasi proyek & fondasi IDE, integrasi multi-provider LLM (Senopati, Gemini, OpenAI, Claude, DeepSeek, Kimi, Ollama), alur pratinjau *diff* per blok (*Accept/Reject*), mode tanpa Docker (`IDE_RUNNER_OPTIONAL`), perbaikan runtime Windows/Herd, serta *refactor* UI/UX *Focus-First* & chat agentic ramah end-user. |
| 2 | **Raden Kurniawan Agung Fitrianto** | `theRadn` | `5025241104` | **Core IDE Infrastructure, Docker Terminal/Kernel, Manajemen Proyek & DevOps** — Migrasi Vue 3 + Inertia, integrasi Monaco Editor & DiffEditor, Terminal WebSocket (`xterm.js` + `terminal-gateway`), eksekusi kernel Docker, manajemen proyek kolaboratif (`project_members`), *Live Site Preview* (`/site/{id}/`), refaktor system prompt Coding Agent, serta CI/CD & deployment server. |
| 3 | **Aji Zaenul Musthofa** | `ajizaenulm33` | `5025241065` | **Chat Persistence, Interaksi Git, Linter & IDE Enhancements** — Penyimpanan riwayat chat relasional (`chat_sessions`, `chat_messages`), fitur **Git IDE** lengkap (`GitPanel`), **Linter Multi-Bahasa** (PHPStan, ESLint, Stylelint, HTMLHint, Python AST), **Chat SSE Streaming** (`StreamChatPanel` & `/api/chat-ai/stream`), pencarian workspace teks/regex (`Ctrl+Shift+F`), template proyek & ekspor ZIP, uji konektivitas provider, serta pembaruan `PETA_FITUR.md`. |
| 4 | **Abdullah Sultan Barizy** | `lamphyon` | `5025241092` | **Autentikasi, LLM Reliability & Mode Bandingkan Model** — Autentikasi pengguna (*Login/Register*), kompatibilitas lintas-OS, *retry* provider (`ProviderUnavailable`) & pelaporan *token usage*, serta implementasi penuh **Mode Bandingkan Model** (*Compare Mode*): eksekusi paralel hingga 6 model, estimasi biaya, *sandbox code checker*, penilai rubrik otomatis 2 putaran (`AnswerJudgeService`), tabel `comparisons`/`comparison_answers`, voting, statistik, dan riwayat. |
| 5 | **Anak Agung Putu Arda Nareswara** | `gungardaa` | `5025241074` | **File Explorer, Security Hardening & Modularisasi Harness** — Fitur *Explorer* (rename, upload ZIP, delete, layout *zoom-responsive*), *security hardening* (batas input prompt, sanitasi error, batas entri ZIP, pembatasan resource kernel, isolasi *PHP preview*), dukungan *Python runner* & *skipped tests* di harness, pembersihan run saat hapus proyek, modularisasi komponen UI harness, serta dokumentasi `docs/HARNESS.md`. |
| 6 | **Addien Zafriyan Al Akhsan** | `RevEnterprise` | `5025241058` | **UI Theme & Chat Quality-of-Life** — Implementasi **Light Mode** beserta tombol pengalih tema (*theme toggle* & `theme-light.css`), fitur **ubah nama & hapus riwayat tugas/chat** (*Chat Rename & Delete* + migrasi `agent_runs.title`), **pemulihan pencarian riwayat percakapan** pada mode Chat (pencarian judul & isi pesan, pemilih sesi, ekspor `.md`, hapus sesi di `StreamChatPanel`), **pencarian riwayat tugas** di `HarnessHistory`, pembersihan berkas usang, serta pembaruan dokumentasi `README.md`. |

---

## Panduan Setup Lokal

### 1. Prasyarat
- **PHP 8.4.1+** (disarankan melalui Laravel Herd atau PHP CLI standar)
- **Composer**
- **Node.js 20.19+ atau 22.18+** & **npm**
- **Git** (pastikan binary `git` tersedia di `PATH`)
- **Docker Desktop** *(opsional — diperlukan untuk Terminal Interaktif, Live PHP Preview terisolasi, sandbox Compare Mode, atau verifikasi tes otomatis harness)*

### 2. Clone & Instalasi Dependensi
```sh
git clone https://github.com/terainfinits/pbkk-fp.git
cd pbkk-fp

cp .env.example .env
composer install
npm install
npm --prefix terminal-gateway install
php artisan key:generate
php artisan migrate
npm run build
```

> **Alternatif satu langkah** (jika Docker Desktop sudah menyala dan ingin sekaligus membangun seluruh image container):
> ```sh
> composer setup
> ```

### 3. Konfigurasi Environment (`.env`)
Sesuaikan variabel penting di file `.env` lokal (**jangan pernah commit file `.env`**):

```dotenv
QUEUE_CONNECTION=database
DB_QUEUE_RETRY_AFTER=660

# Mode Agentic Coding: true = bisa langsung dipakai tanpa Docker; false = wajib verifikasi Docker
IDE_RUNNER_OPTIONAL=true

# Gateway LLM Default (Senopati ITS / Ollama)
SENOPATI_BASE_URL=https://senopati.lab-alpro.com
SENOPATI_ENDPOINT=https://senopati.lab-alpro.com/llm-gateway/v1/chat/completions
SENOPATI_API_KEY=
SENOPATI_MODEL=qwen3:14b
OLLAMA_BASE_URL=http://localhost:11434
OLLAMA_MODEL=qwen3:14b

# Opsional: aktifkan paralelisme worker untuk Mode Bandingkan Model
PHP_CLI_SERVER_WORKERS=4

# Terminal Interaktif (samakan dengan JWT_SECRET di terminal-gateway/.env, min. 32 karakter)
TERMINAL_JWT_SECRET=
```

### 4. Menjalankan Aplikasi
- **Mode Pengembangan Lengkap** (menjalankan Laravel server, queue listener, Vite, dan terminal-gateway sekaligus):
  ```sh
  composer run dev
  ```
- **Mode Ringkas** (hanya aplikasi web Laravel tanpa terminal-gateway):
  ```sh
  php artisan serve
  ```
  Lalu buka `http://127.0.0.1:8000` (atau gunakan **Laravel Herd**).

### 5. Setup Docker (Opsional — Sandbox, Preview PHP, & Verifikasi Harness)
Pastikan **Docker Desktop** aktif (pada Windows, aktifkan *WSL 2* saat instalasi), lalu bangun seluruh image lokal dengan satu perintah:

```sh
composer docker:build
```

Perintah tersebut membangun 3 image:
1. `sandbox-runner:latest` — sandbox eksekusi kode & terminal interaktif (`terminal-gateway`).
2. `ide-preview-php:local` — container terisolasi untuk menjalankan pratinjau situs proyek `/site/{id}/`.
3. `harness-php:local` — container verifikasi pengujian otomatis *Coding Agent* (ubah `IDE_RUNNER_OPTIONAL=false` lalu jalankan `php artisan config:clear` untuk mengaktifkan verifikasi wajib).

Untuk menjalankan **Terminal Interaktif** (`terminal-gateway`, WebSocket port `8081`):
1. Salin `terminal-gateway/.env.example` menjadi `terminal-gateway/.env`.
2. Samakan nilai `JWT_SECRET` (di `terminal-gateway/.env`) dengan `TERMINAL_JWT_SECRET` (di `.env` Laravel), minimal 32 karakter.
3. Jalankan `composer run dev` atau `composer start`.

---

## Ringkasan Fitur Utama

### Mode Agentic Coding (Tanpa Docker vs Dengan Docker)
- **Tanpa Docker (default siap pakai):** Dengan `IDE_RUNNER_OPTIONAL=true`, buka `/ide`, klik **Kunci API** untuk mengisi key (**Senopati**, **Google Gemini**, **OpenAI**, **Anthropic Claude**, **DeepSeek**, **Kimi**, atau **Ollama**), lalu kirim prompt. Agen akan memeriksa file, menyusun rencana, melakukan perubahan pada *isolated Git worktree*, dan menampilkan pratinjau **Per Blok (`Terima` / `Tolak`)** di editor.
- **Dengan Verifikasi Docker (opsional):** Atur `IDE_RUNNER_OPTIONAL=false` setelah membangun `harness-php:local` agar agen menjalankan pengujian otomatis di container terisolasi tanpa jaringan (`--network=none`) sebelum patch dapat diterapkan.

### Mode Bandingkan Model (*Compare Mode*)
Di `/ide`, tombol **Bandingkan** pada header panel chat mengirim satu prompt secara paralel ke hingga **6 model** yang memiliki API key:
- Menampilkan latensi, jumlah token input/output, dan estimasi biaya (berdasarkan tabel `prices` di `config/chat_ai.php`).
- Blok kode terbesar di-lint dan dijalankan di sandbox Docker.
- Penilai AI (1–2 model) memberi **Skor kualitas 0–100** secara anonim dua putaran berdasarkan rubrik; skor akhir = `60%` penilai + `40%` hasil cek kode.
- Tersedia fitur **Pilih terbaik** (voting), **Statistik**, dan **Riwayat**.

### Fitur IDE Tambahan
- **Chat SSE Streaming:** Mode streaming jawaban real-time di IDE (`StreamChatPanel`) dan API (`POST /api/chat-ai/stream`).
- **Interaksi Git & Linter Multi-Bahasa:** Panel Git (`status`, `stage/unstage`, `commit`, `diff`, `branch`) serta linter **PHPStan**, **ESLint**, **Stylelint**, **HTMLHint**, dan **Python AST** dengan marker di Monaco Editor & tab *Problems*.
- **Manajemen Proyek Kolaboratif & Live Preview:** Buat proyek dari template starter (PHP, HTML, Python, Node.js), ekspor ZIP, bagikan ke kolaborator via email (`project_members`), dan lihat hasil langsung di `/site/{id}/`.
- **Pencarian Workspace & Tema:** Pencarian teks/regex lintas file (`Ctrl+Shift+F`) serta dukungan **Dark/Light Mode**.

---

## Secure LLM Chat API Hub

Endpoint API bertoken **Laravel Sanctum** dengan validasi `FormRequest`, `API Resource`, dan pencatatan log ke tabel `ai_chat_logs`.

### Mendapatkan Token
Buat akun melalui halaman `/register`, lalu jalankan `php artisan tinker`:
```php
$user = App\Models\User::where('email', 'anggota@example.com')->firstOrFail();
$user->createToken('demo', ['*'], now()->addDay())->plainTextToken;
```

### Kontrak Endpoint
- **Sinkron:** `POST /api/chat-ai`
- **Streaming (SSE):** `POST /api/chat-ai/stream`
- **Headers:** `Authorization: Bearer <TOKEN>`, `Accept: application/json`, `Content-Type: application/json`
- **Body:** `{"prompt": "Jelaskan middleware Laravel!"}` (wajib string, maks. 1000 karakter)

```sh
curl -X POST http://127.0.0.1:8000/api/chat-ai \
  -H "Authorization: Bearer <TOKEN>" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{"prompt":"Jelaskan middleware!"}'
```

| HTTP | Arti |
|---|---|
| `200` | Sukses — respons JSON berisi `session_id` (ID `ai_chat_logs`), `model_used`, `prompt`, `ai_response`, `timestamp` |
| `401` | Token tidak ada, tidak valid, kedaluwarsa, atau dicabut |
| `422` | Validasi prompt gagal (`errors.prompt`) |
| `502` | Provider menolak request atau mengembalikan respons kosong/tidak valid |
| `503` | Ollama tidak tersedia dan fallback Senopati tidak dikonfigurasi/tidak terhubung |

---

## Daftar Rute Utama
- `/` — redirect ke `/projects` (sudah login) atau `/login`
- `/login`, `/register` — autentikasi pengguna
- `/projects` — daftar, pembuatan (template), ekspor ZIP, dan kolaborasi proyek
- `/ide` — halaman utama Web IDE (Explorer, Git, Search, Editor, Linter, Terminal, Coding Agent, Compare Mode)
- `/site/{id}/` — situs pratinjau proyek dalam container `ide-preview-php:local` (khusus owner/member)
- `POST /api/chat-ai` & `POST /api/chat-ai/stream` — Secure LLM Chat API Hub (Sanctum)
- `/up` — health check aplikasi

---

## Pengujian Otomatis
```sh
php artisan test
npm run types:check
```
