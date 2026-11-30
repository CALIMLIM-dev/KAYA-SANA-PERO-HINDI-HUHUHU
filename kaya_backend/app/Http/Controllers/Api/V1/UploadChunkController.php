<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\ChunkedUploads;
use Illuminate\Http\Request;

/** POST /uploads/chunk - one piece of a file too large to send at once. See ChunkedUploads. */
class UploadChunkController extends Controller
{
    public function store(Request $request)
    {
        $data = $request->validate([
            'id' => ['required', 'string', 'regex:/^[a-f0-9]{16,64}$/'],
            'index' => ['required', 'integer', 'min:0', 'max:' . (ChunkedUploads::MAX_PARTS - 1)],
            'total' => ['required', 'integer', 'min:1', 'max:' . ChunkedUploads::MAX_PARTS, 'gt:index'],
            'name' => ['required', 'string', 'max:200'],
            'type' => ['nullable', 'string', 'max:100'],
            // Under the 1 MB the web server allows, with the form around it.
            'chunk' => ['required', 'file', 'max:1000'],
        ]);

        ChunkedUploads::store(
            $request->user()->id, $data['id'], (int) $data['index'], (int) $data['total'],
            $data['name'], (string) ($data['type'] ?? ''), $request->file('chunk'),
        );

        return response()->json(['success' => true, 'data' => null, 'message' => 'OK']);
    }
}
