<?php
declare(strict_types=1);
namespace App\Http;

final class HttpException extends \RuntimeException
{
    public function __construct(
        public int $status,
        public string $title,
        public string $detail = '',
        public array $errors = []
    ) {
        parent::__construct($detail ?: $title);
    }
}