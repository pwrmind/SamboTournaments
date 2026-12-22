<?php
declare(strict_types=1);
namespace App\Http;

final class JsonResponse
{
    public function __construct(public mixed $data, public int $status = 200) {}
}