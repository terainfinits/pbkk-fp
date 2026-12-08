<?php
// Fitur: Explorer, pembuatan dan unggah file
// connect with ../../../../../routes/web.php, ../../../../Services/AgentIde/FileExplorerService.php, ../../Controller.php

namespace App\Http\Controllers\Api\AgentIde;

use App\Http\Controllers\Controller;
use App\Services\AgentIde\FileExplorerService;
use Illuminate\Http\Request;

class FileController extends Controller
{
    public function __construct(private FileExplorerService $files)
    {
    }

    public function tree(Request $request)
    {
        $result = $this->files->scanTree($request->input('directory', ''));

        return response()->json(['success' => true] + $result);
    }

    public function read(Request $request)
    {
        $path = $request->input('path');
        if (!$path) {
            return response()->json(['success' => false, 'error' => 'Path is required'], 400);
        }

        $result = $this->files->readFile($path);
        if (!$result) {
            return response()->json(['success' => false, 'error' => 'File not found or access denied'], 404);
        }

        return response()->json(['success' => true] + $result);
    }

    public function save(Request $request)
    {
        $path = $request->input('path');
        if (!$path) {
            return response()->json(['success' => false, 'error' => 'Path is required'], 400);
        }

        $result = $this->files->saveFile($path, $request->input('content', ''));

        return response()->json(['success' => true, 'message' => 'File saved successfully'] + $result);
    }

    public function create(Request $request)
    {
        $path = $request->input('path');
        $type = $request->input('type', 'file');

        if (!$path) {
            return response()->json(['success' => false, 'error' => 'Path is required'], 400);
        }

        $result = $this->files->createItem($path, $type, $request->input('content') ?? '');

        if (!$result['ok']) {
            return response()->json(['success' => false, 'error' => $result['error']], 409);
        }

        return response()->json([
            'success' => true,
            'message' => ucfirst($type) . ' created successfully',
            'path' => $result['path'],
        ]);
    }

    public function delete(Request $request)
    {
        $path = $request->input('path');
        if (!$path) {
            return response()->json(['success' => false, 'error' => 'Path is required'], 400);
        }

        $deletedPath = $this->files->deleteItem($path);
        if ($deletedPath === null) {
            return response()->json(['success' => false, 'error' => 'Item not found or access denied'], 404);
        }

        return response()->json(['success' => true, 'message' => 'Deleted successfully', 'path' => $deletedPath]);
    }

    /**
     * Rename an existing file or directory. Only the final name changes;
     * the parent directory stays the same.
     *
     * POST /ide/api/file/rename
     * Body: { path: string, newName: string }
     */
    public function rename(Request $request)
    {
        $path = $request->input('path');
        $newName = $request->input('newName');

        if (!$path || !$newName) {
            return response()->json(['success' => false, 'error' => 'Path and new name are required'], 400);
        }

        $newPath = $this->files->renameItem($path, $newName);
        if ($newPath === null) {
            return response()->json(['success' => false, 'error' => 'Rename failed. Check name validity, duplicates, or permissions.'], 400);
        }

        return response()->json([
            'success' => true,
            'message' => 'Renamed successfully',
            'oldPath' => $path,
            'newPath' => $newPath,
        ]);
    }

    /**
     * Upload a single file or a .zip archive into the workspace.
     *
     * POST /ide/api/file/upload  (multipart/form-data)
     * Body: { upload: File, targetDirectory: string }
     */
    public function upload(Request $request)
    {
        $file = $request->file('upload');
        $targetDirectory = (string) $request->input('targetDirectory', '');

        if (!$file) {
            // PHP upload limits exceeded (upload_max_filesize/post_max_size)
            return response()->json(['success' => false, 'error' => 'No file received. File may exceed upload limits (max 2MB).'], 413);
        }

        $result = $this->files->uploadFile($file, $targetDirectory);

        if (!$result['ok']) {
            return response()->json(['success' => false, 'error' => $result['error']], 400);
        }

        return response()->json([
            'success' => true,
            'message' => 'Upload completed successfully',
            'path' => $result['path'],
        ]);
    }

    public function preview(Request $request, string $project, string $path)
    {
        $request->query->set('project', $project);
        $fullPath = $this->files->resolveExistingPath($path);
        abort_unless($fullPath && is_file($fullPath), 404);

        $ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
        $mimeMap = [
            'html' => 'text/html; charset=UTF-8',
            'htm' => 'text/html; charset=UTF-8',
            'css' => 'text/css; charset=UTF-8',
            'js' => 'application/javascript; charset=UTF-8',
            'mjs' => 'application/javascript; charset=UTF-8',
            'json' => 'application/json; charset=UTF-8',
            'svg' => 'image/svg+xml',
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'ico' => 'image/x-icon',
            'woff' => 'font/woff',
            'woff2' => 'font/woff2',
            'ttf' => 'font/ttf',
            'mp3' => 'audio/mpeg',
            'wav' => 'audio/wav',
            'ogg' => 'audio/ogg',
            'mp4' => 'video/mp4',
            'webm' => 'video/webm',
            'txt' => 'text/plain; charset=UTF-8',
            'xml' => 'application/xml; charset=UTF-8',
            'csv' => 'text/csv; charset=UTF-8',
        ];
        abort_unless(isset($mimeMap[$ext]), 403, 'Tipe file ini tidak didukung untuk pratinjau browser.');

        return response()->file($fullPath, [
            'Content-Type' => $mimeMap[$ext],
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }
}
