<?php

namespace App\Enums;

enum AmCmcMemoCategory: string
{
    case ReceivedFromLines = 'received_from_lines';
    case ForwardedToSmCmc = 'forwarded_to_sm_cmc';
    case ProcessedByCmc = 'processed_by_cmc';
    case ApprovedByDgmCmc = 'approved_by_dgm_cmc';

    public function label(): string
    {
        return match ($this) {
            self::ReceivedFromLines => 'SDMs Received from Line Managers',
            self::ForwardedToSmCmc => 'SDMs forwarded to SM CMC',
            self::ProcessedByCmc => 'SDMs Processed by CMC',
            self::ApprovedByDgmCmc => 'SDMs Approved by Dy. HOD/CMC',
        };
    }
}
