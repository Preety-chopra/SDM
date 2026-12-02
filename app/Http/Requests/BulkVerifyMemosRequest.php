<?php

namespace App\Http\Requests;

use App\Models\ServiceDeficiencyMemo;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BulkVerifyMemosRequest extends FormRequest
{
    public const PENDING_CATEGORIES = ['pending', 'pending_action', 'urgent_pending_action'];

    private const PAGE_SIZE = 15;

    public function authorize(): bool
    {
        return $this->user()->can('bulkVerify', ServiceDeficiencyMemo::class);
    }

    public function rules(): array
    {
        return [
            'category' => ['nullable', Rule::in(self::PENDING_CATEGORIES)],
            'memo_ids' => ['required', 'array', 'list', 'min:1', 'max:'.self::PAGE_SIZE],
            'memo_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ];
    }

    /** @return list<int> */
    public function memoIds(): array
    {
        return array_map(intval(...), $this->validated('memo_ids'));
    }

    public function pendingUrl(): string
    {
        $category = $this->input('category');

        return route('sdm-memos.index', ['category' => in_array($category, self::PENDING_CATEGORIES, true) ? $category : 'pending']);
    }

    protected function getRedirectUrl(): string
    {
        return $this->pendingUrl();
    }
}
