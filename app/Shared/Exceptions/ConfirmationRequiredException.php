<?php

namespace App\Shared\Exceptions;

use App\Shared\Api\ApiResponseBuilder;
use Illuminate\Http\JsonResponse;

/** Bukan penolakan: permintaan boleh dikirim ulang dengan tanda konfirmasi yang disebut di `meta.confirm_with`. */
class ConfirmationRequiredException extends ApiException
{
    /** @param  array<string,mixed>  $meta */
    public function __construct(string $code, string $message, string $confirmWith, array $meta = [])
    {
        parent::__construct($code, $message, 409, [], ['confirm_with' => $confirmWith] + $meta);
    }

    public function render(): JsonResponse
    {
        return ApiResponseBuilder::warning($this->codeName, $this->getMessage(), $this->errors, $this->meta, $this->status);
    }
}
