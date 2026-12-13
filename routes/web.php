<?php

// Fitur: Halaman IDE dan navigasi
// connect with ../app/Http/Controllers/AgentIdeController.php, ../app/Http/Controllers/Api/AgentIde/ChatController.php, ../app/Http/Controllers/Api/AgentIde/ChatSessionController.php
// connect with ../app/Http/Controllers/Api/AgentIde/FileController.php, ../app/Http/Controllers/Api/AgentIde/KernelController.php, ../app/Http/Controllers/Api/AgentIde/TerminalController.php
// connect with ../app/Http/Controllers/AuthController.php, ../app/Http/Controllers/SiteController.php, ../bootstrap/app.php, ../resources/js/composables/useIdeApi.ts
// connect with ../resources/js/pages/Auth/Login.vue, ../resources/js/pages/Auth/Register.vue, ../resources/views/errors/404.blade.php
// connect with ../tests/Feature/AgentIdeKernelTest.php, ../tests/Feature/AuthTest.php, ../tests/Feature/ChatStorageTest.php
// connect with ../tests/Feature/ExampleTest.php, ../tests/Feature/IdePromptTest.php, ./harness.php

use App\Http\Controllers\AgentIdeController;
use App\Http\Controllers\ApiTokenController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\SiteController;
use App\Http\Controllers\Api\AgentIde\ChatController;
use App\Http\Controllers\Api\AgentIde\ChatSessionController;
use App\Http\Controllers\Api\AgentIde\CompareController;
use App\Http\Controllers\Api\AgentIde\FileController;
use App\Http\Controllers\Api\AgentIde\GitController;
use App\Http\Controllers\Api\AgentIde\KernelController;
use App\Http\Controllers\Api\AgentIde\LintController;
use App\Http\Controllers\Api\AgentIde\TerminalController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::get('/', fn() => redirect()->route(Auth::check() ? 'projects.index' : 'login'));

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:6,1');
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register']);
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    // Fitur: API chat bertoken dan log penggunaan (Manajemen token Sanctum & log UI)
    Route::prefix('api-tokens')->name('api-tokens.')->group(function () {
        Route::get('/', [ApiTokenController::class, 'index'])->name('index');
        Route::post('/', [ApiTokenController::class, 'store'])->name('store');
        Route::delete('/{token}', [ApiTokenController::class, 'destroy'])->whereNumber('token')->name('destroy');
    });

    // Fitur: Manajemen proyek
    // connect with ../app/Services/AgentIde/Projects.php, ../app/Http/Controllers/AuthController.php
    Route::prefix('projects')->name('projects.')->group(function () {
        Route::get('/', [\App\Services\AgentIde\Projects::class, 'index'])->name('index');
        Route::post('/', [\App\Services\AgentIde\Projects::class, 'create'])->name('store');
        Route::match(['put', 'patch'], '/{workspace}', [\App\Services\AgentIde\Projects::class, 'rename'])->name('update');
        Route::delete('/{workspace}', [\App\Services\AgentIde\Projects::class, 'delete'])->name('destroy');
        Route::get('/{workspace}/members', [\App\Services\AgentIde\Projects::class, 'members'])->name('members');
        Route::post('/{workspace}/members', [\App\Services\AgentIde\Projects::class, 'share'])->name('members.store');
        Route::delete('/{workspace}/members/{user}', [\App\Services\AgentIde\Projects::class, 'unshare'])->name('members.destroy');
        Route::get('/{workspace}/download', [\App\Services\AgentIde\Projects::class, 'download'])->name('download');
    });

    // Fitur: Situs proyek
    // connect with ../app/Http/Controllers/SiteController.php, ../app/Services/AgentIde/Projects.php
    // // Ganti Route::get menjadi Route::match(['get', 'post'])
    Route::any('/site/{project}/{path?}', [SiteController::class, 'show'])
        ->where('project', '^[0-9]+$')
        ->where('path', '.*')
        ->name('site.show');

    Route::prefix('ide')->name('ide.')->group(function () {
        Route::get('/', [AgentIdeController::class, 'index'])->name('index');
        Route::get('/preview/{project}/{path}', [FileController::class, 'preview'])->where('path', '.*')->name('preview');

        Route::get('/api/projects', [\App\Services\AgentIde\Projects::class, 'listing']);
        Route::post('/prepare-project', [\App\Services\AgentIde\Projects::class, 'prepare']);
        Route::prefix('api')->name('api.')->group(function () {
            Route::get('/tree', [FileController::class, 'tree'])->name('tree');
            Route::post('/file/read', [FileController::class, 'read'])->name('file.read');
            Route::post('/file/save', [FileController::class, 'save'])->name('file.save');
            Route::post('/file/create', [FileController::class, 'create'])->name('file.create');
            Route::post('/file/delete', [FileController::class, 'delete'])->name('file.delete');
            Route::post('/file/rename', [FileController::class, 'rename'])->name('file.rename');
            Route::post('/file/upload', [FileController::class, 'upload'])->name('file.upload');
            Route::post('/file/search', [FileController::class, 'search'])->name('file.search');
            Route::get('/project/download', [\App\Services\AgentIde\Projects::class, 'download'])->name('project.download');

            Route::get('/kernels', [KernelController::class, 'index'])->name('kernels');
            Route::post('/code/run', [KernelController::class, 'run'])->name('code.run');
            Route::post('/agent/prompt', [ChatController::class, 'prompt'])->name('agent.prompt');
            Route::post('/agent/stream', [ChatController::class, 'stream'])->middleware('throttle:30,1')->name('agent.stream');
            Route::post('/agent/test-connection', [ChatController::class, 'testConnection'])->middleware('throttle:30,1')->name('agent.test');

            Route::prefix('compare')->name('compare.')->group(function () {
                Route::get('/', [CompareController::class, 'index'])->name('index');
                Route::post('/', [CompareController::class, 'store'])->middleware('throttle:30,1')->name('store');
                Route::get('/stats', [CompareController::class, 'stats'])->name('stats');
                Route::get('/{comparison}', [CompareController::class, 'show'])->whereNumber('comparison')->name('show');
                Route::delete('/{comparison}', [CompareController::class, 'destroy'])->whereNumber('comparison')->name('destroy');
                Route::post('/{comparison}/run', [CompareController::class, 'run'])->whereNumber('comparison')->middleware('throttle:60,1')->name('run');
                Route::post('/{comparison}/check', [CompareController::class, 'check'])->whereNumber('comparison')->middleware('throttle:60,1')->name('check');
                Route::post('/{comparison}/judge', [CompareController::class, 'judge'])->whereNumber('comparison')->middleware('throttle:20,1')->name('judge');
                Route::post('/{comparison}/vote', [CompareController::class, 'vote'])->whereNumber('comparison')->name('vote');
            });

            Route::get('/chats', [ChatSessionController::class, 'index'])->name('chats.index');
            Route::post('/chats', [ChatSessionController::class, 'store'])->name('chats.store');
            Route::get('/chats/{id}', [ChatSessionController::class, 'show'])->name('chats.show');
            Route::get('/chats/{id}/export', [ChatSessionController::class, 'export'])->name('chats.export');
            Route::put('/chats/{id}', [ChatSessionController::class, 'update'])->name('chats.update');
            Route::delete('/chats/{id}', [ChatSessionController::class, 'destroy'])->name('chats.destroy');

            Route::post('/terminal/execute', [\App\Http\Controllers\Api\AgentIde\TerminalController::class, 'execute'])->name('terminal.execute');
            Route::post('/terminal/session', [TerminalController::class, 'createSession'])->name('terminal.session');

            Route::prefix('git')->name('git.')->group(function () {
                Route::get('/status', [GitController::class, 'status'])->name('status');
                Route::post('/init', [GitController::class, 'init'])->name('init');
                Route::post('/stage', [GitController::class, 'stage'])->name('stage');
                Route::post('/unstage', [GitController::class, 'unstage'])->name('unstage');
                Route::post('/discard', [GitController::class, 'discard'])->name('discard');
                Route::post('/commit', [GitController::class, 'commit'])->name('commit');
                Route::post('/diff', [GitController::class, 'diff'])->name('diff');
                Route::post('/branch', [GitController::class, 'branch'])->name('branch');
            });

            Route::prefix('lint')->name('lint.')->group(function () {
                Route::get('/tools', [LintController::class, 'tools'])->name('tools');
                Route::post('/file', [LintController::class, 'file'])->name('file');
                Route::post('/project', [LintController::class, 'project'])->name('project');
            });
        });
    });
});

require __DIR__ . '/harness.php';

Route::fallback(fn() => response()->view('errors.404', [], 404));
