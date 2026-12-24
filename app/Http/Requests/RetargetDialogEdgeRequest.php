<?php

namespace App\Http\Requests;

class RetargetDialogEdgeRequest extends CurrentWorldRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'targetNodeId' => [
                'required',
                'integer',
                $this->existsOnCurrentWorld('dialog_nodes')
                    ->where('source_dialog_id', $this->route('dialog')->id)
                    ->whereNot('type', 'start'),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'targetNodeId.exists' => 'Wybierz kwestię z tego dialogu inną niż start.',
        ];
    }
}
