<?php

namespace App\Domain\Banking\Http\Requests;

use App\Domain\Banking\Http\Requests\Concerns\RouteBankingMember;
use App\Domain\Banking\Models\FinancingRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/v1/cga/members/{member}/banking/file : « Produire le dossier PDF » (F-BNK-06), pour le dossier ou pour
 * une de ses demandes de financement (cherchée parmi celles du dossier).
 */
class ProduceBankingFileRequest extends FormRequest
{
    use RouteBankingMember;

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'financing_request_id' => ['nullable', 'string', 'size:26', Rule::exists('financing_requests', 'id')->where('member_id', $this->member()->id)],
        ];
    }

    public function financingRequest(): ?FinancingRequest
    {
        $id = $this->validated('financing_request_id');

        return is_string($id) ? FinancingRequest::query()->where('member_id', $this->member()->id)->findOrFail($id) : null;
    }
}
