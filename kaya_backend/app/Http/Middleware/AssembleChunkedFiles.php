<?php

namespace App\Http\Middleware;

use App\Support\ChunkedUploads;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/*
    Puts back together any file the app sent in pieces, before anything reads
    the request. A field "chunked:<id>" becomes the uploaded file it stands
    for, alone or in a list (photos[]). See ChunkedUploads.
*/
class AssembleChunkedFiles
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = auth('sanctum')->user();
        if (! $user || ! $request->isMethod('post') && ! $request->isMethod('put')) {
            return $next($request);
        }

        $found = false;
        foreach ($request->request->all() as $key => $value) {
            $isToken = fn ($v) => is_string($v) && str_starts_with($v, ChunkedUploads::PREFIX);
            if (! $isToken($value) && ! (is_array($value) && $value !== [] && array_filter($value, $isToken) === $value)) {
                continue;
            }

            $files = [];
            foreach ((array) $value as $token) {
                $id = substr($token, strlen(ChunkedUploads::PREFIX));
                $file = ChunkedUploads::validId($id) ? ChunkedUploads::assemble($user->id, $id) : null;
                if ($file === null) {
                    return response()->json([
                        'success' => false, 'data' => null,
                        'message' => 'The upload did not finish. Please try again.',
                    ], 422);
                }
                $files[] = $file;
            }

            $request->request->remove($key);
            $request->files->set($key, is_array($value) ? $files : $files[0]);
            $found = true;
        }

        // Laravel keeps the files it read; make it read them again.
        if ($found) {
            (fn () => $this->convertedFiles = null)->call($request);
        }

        return $next($request);
    }
}
