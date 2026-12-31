<?php

namespace App\Services;

use Carbon\Carbon;

class MessageTemplateRenderer
{
    public function render(string $templateKey, array $data): string
    {
        $cliente = trim((string) ($data['cliente_nome'] ?? 'cliente')) ?: 'cliente';
        $parcela = (string) ($data['parcela_numero'] ?? '1');
        $valor = 'R$ ' . number_format((float) ($data['valor'] ?? 0), 2, ',', '.');
        $vencimento = $data['vencimento'] instanceof Carbon
            ? $data['vencimento']->format('d/m/Y')
            : (string) ($data['vencimento'] ?? '');
        $categoria = strtoupper((string) ($data['category'] ?? 'DUE_TODAY'));
        $diasAtraso = max(0, (int) ($data['dias_atraso'] ?? 0));
        $pixKey = trim((string) ($data['pix_key'] ?? ''));

        $situacao = $categoria === 'OVERDUE'
            ? "em atraso há {$diasAtraso} " . ($diasAtraso === 1 ? 'dia' : 'dias')
            : 'com vencimento hoje';

        return match ($templateKey) {
            'summary' => trim(
                "Olá, *{$cliente}*! Parcela #{$parcela} no valor de *{$valor}* está {$situacao} ({$vencimento})."
            ),
            'summary_2' => trim(
                "*{$cliente}*, lembrete da parcela #{$parcela} (*{$valor}*), vencimento {$vencimento} ({$situacao})."
            ),
            'pix_key' => trim(
                "Olá, *{$cliente}*! Segue o PIX para pagamento da parcela #{$parcela} (*{$valor}*, {$situacao}):\n"
                . ($pixKey !== '' ? "🔑 *Chave PIX:* `{$pixKey}`" : 'Solicite a chave PIX ao atendimento.')
            ),
            default => trim(
                "Olá, *{$cliente}*! Identificamos a parcela #{$parcela} ({$situacao}).\n"
                . "📅 *Vencimento:* {$vencimento}\n"
                . "💰 *Valor:* {$valor}\n"
                . ($pixKey !== '' ? "🔑 *PIX:* `{$pixKey}`\n" : '')
                . 'Em caso de pagamento já realizado, desconsidere esta mensagem.'
            ),
        };
    }
}