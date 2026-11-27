<?php

namespace App\Http\Controllers\V1\Media;

use App\Domain\Media\UploadService;
use App\Http\Controllers\Controller;
use App\Support\Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Upload intents and chunked uploads to the application broker (specification section 18):
 *
 *   POST /uploads                 -> 201 { uploadId, mediaId, chunkBytes, expiresAt }
 *   PUT  /uploads/{id}/chunks     raw bytes + "Content-Range: bytes start-end/total" -> { offset, state }
 *   GET  /uploads/{id}            state and verified offset (resume point)
 *   POST /uploads/{id}/complete   -> 202 { mediaId, state }
 */
class UploadController extends Controller
{
    public function __construct(private readonly UploadService $uploads) {}

    public function store(Request $request): JsonResponse
    {
        $data = Api::input($request, [
            'taskId' => 'nullable|string',
            'submissionDraftId' => 'nullable|string',
            'category' => 'nullable|string',
            'name' => 'nullable|string',
            'sizeBytes' => 'nullable|integer',
            'mimeType' => 'nullable|string|max:255',
            'sha256' => ['nullable', 'string', 'regex:/^[A-Fa-f0-9]{64}$/'],
        ], [
            'name.string' => 'Invalid file name.',
            'sizeBytes.integer' => "Empty files can't be uploaded.",
            'category.string' => 'Unsupported upload category.',
            'sha256.regex' => 'Send the SHA-256 of the file as 64 hexadecimal characters.',
        ]);

        return response()->json($this->uploads->createIntent($data), 201);
    }

    public function chunk(Request $request, string $id): JsonResponse
    {
        $this->uploads->ownIntent($id);

        $header = $request->headers->get('Content-Range');
        if ($header !== null) {
            if (! preg_match('#^bytes (\d{1,19})-(\d{1,19})/(\d{1,19})$#', trim($header), $m)) {
                Api::validation(['range' => 'Invalid byte range.']);
            }
            [$start, $last, $total] = [(int) $m[1], (int) $m[2], (int) $m[3]];
            $bytes = (string) $request->getContent();
            if ($last < $start || strlen($bytes) !== $last - $start + 1) {
                Api::validation(['range' => 'The request body does not match the Content-Range header.']);
            }

            return response()->json($this->uploads->receive($id, $start, $last + 1, $total, $bytes));
        }

        // Mock-style client: a declared range without data. Only for the development sign-in mode.
        if (config('portal.dev_login') && $request->isJson()) {
            $data = Api::input($request, ['start' => 'required|integer|min:0', 'end' => 'required|integer|min:1', 'total' => 'required|integer|min:1']);

            return response()->json($this->uploads->receive($id, (int) $data['start'], (int) $data['end'], (int) $data['total'], null));
        }

        Api::validation(['range' => 'Send the chunk as binary data with a Content-Range header.']);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json($this->uploads->describe($id));
    }

    public function complete(string $id): JsonResponse
    {
        $result = $this->uploads->complete($id);

        return response()->json(['mediaId' => $result['mediaId'], 'state' => $result['state']], $result['accepted'] ? 202 : 200);
    }
}
