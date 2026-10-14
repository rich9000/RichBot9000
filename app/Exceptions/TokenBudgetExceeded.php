<?php

namespace App\Exceptions;

use RuntimeException;

class TokenBudgetExceeded extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $budget
     */
    public function __construct(public array $budget = [], ?string $message = null)
    {
        parent::__construct($message ?: 'AI is paused. Buy a pack or ask an admin for a grant.');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'success' => false,
            'error' => $this->getMessage(),
            'message' => $this->getMessage(),
            'code' => 'token_budget_exceeded',
            'budget' => $this->budget,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toStreamEvent(): array
    {
        return [
            'type' => 'error',
            'error' => $this->getMessage(),
            'code' => 'token_budget_exceeded',
            'budget' => $this->budget,
        ];
    }
}
