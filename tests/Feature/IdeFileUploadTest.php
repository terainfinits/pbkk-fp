<?php

use App\Services\AgentIde\FileExplorerService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;

it('rejects ZIP archives with too many entries and removes the temporary archive', function () {
    $fixture = tempnam(sys_get_temp_dir(), 'zip_fixture_');
    $archive = new ZipArchive();
    expect($archive->open($fixture, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue();
    for ($i = 0; $i < 10001; $i++) {
        $archive->addFromString('file-'.$i.'.txt', '');
    }
    $archive->close();

    $target = 'zip-limit-'.bin2hex(random_bytes(5));
    $workspace = base_path('folder-generated');
    $existingTempFiles = glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'upload_*') ?: [];

    try {
        $upload = new UploadedFile($fixture, 'many-entries.zip', 'application/zip', UPLOAD_ERR_OK, true);
        $result = app(FileExplorerService::class)->uploadFile($upload, $target);

        expect($result['ok'])->toBeFalse()
            ->and($result['error'])->toContain('too many entries');
    } finally {
        if (is_file($fixture)) {
            unlink($fixture);
        }
        File::deleteDirectory($workspace.DIRECTORY_SEPARATOR.$target);
    }

    $newTempFiles = array_diff(glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'upload_*') ?: [], $existingTempFiles);
    expect($newTempFiles)->toBeEmpty();
});
