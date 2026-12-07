<?php

declare(strict_types=1);

namespace App\Services\Apollo;

use App\Models\User;

/**
 * Pontuação do formulário (0–50) e faixa do lead, conforme o acordo comercial
 * com o Apollo: volume por embarque + papel na decisão; "Não, compramos no
 * mercado interno" fica Fora do ICP independente da pontuação.
 */
final class LeadScoring
{
    private const OUT_OF_ICP_EXPERIENCE = 'Não, compramos no mercado interno';

    /**
     * @return array{score: int, faixa: string}
     */
    public static function for(User $user): array
    {
        $score = self::volumePoints($user->import_volume) + self::rolePoints($user->decision_role);

        if ($user->import_experience === self::OUT_OF_ICP_EXPERIENCE) {
            return ['score' => $score, 'faixa' => 'Fora do ICP'];
        }

        $faixa = match (true) {
            $score >= 35 => 'A',
            $score >= 20 => 'B',
            default => 'C',
        };

        return ['score' => $score, 'faixa' => $faixa];
    }

    private static function volumePoints(?string $answer): int
    {
        return match ($answer) {
            'Contêiner cheio, com frequência' => 40,
            'Contêiner cheio, esporadicamente' => 25,
            'Menos de um contêiner' => 10,
            default => 0,
        };
    }

    private static function rolePoints(?string $answer): int
    {
        return match ($answer) {
            'Decido a compra' => 10,
            'Participo da decisão', 'Pesquiso e levo para aprovação' => 6,
            default => 0,
        };
    }
}
