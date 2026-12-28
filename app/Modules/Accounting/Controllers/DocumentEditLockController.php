<?php

namespace App\Modules\Accounting\Controllers;

use App\Shared\Api\ApiResponseBuilder;
use App\Shared\TransactionLifecycle\DocumentEditLockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DocumentEditLockController
{
    public function __construct(private readonly DocumentEditLockService $locks) {}

    public function acquire(Request $request): JsonResponse
    {
        $data = $request->validate($this->documentRules() + [
            'token' => ['nullable', 'string', 'max:40'],
            'opening' => ['nullable', 'boolean'],
        ]);
        $user = $request->user();

        return ApiResponseBuilder::success($this->locks->acquire(
            $data['resource'],
            (int) $data['document_id'],
            (int) $user->id,
            (string) $user->name,
            $data['token'] ?? null,
            (bool) ($data['opening'] ?? false),
        ));
    }

    public function release(Request $request): JsonResponse
    {
        $data = $request->validate($this->documentRules() + ['token' => ['required', 'string', 'max:40']]);
        $this->locks->release($data['resource'], (int) $data['document_id'], $data['token']);

        return ApiResponseBuilder::success(null);
    }

    /** @return array<string,mixed> */
    private function documentRules(): array
    {
        return [
            'resource' => ['required', 'string', Rule::in(array_keys(DocumentEditLockService::RESOURCES))],
            'document_id' => ['required', 'integer', 'min:1'],
        ];
    }
}
