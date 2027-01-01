<?php

namespace App\Jobs;

use App\Models\Cliente;
use App\Models\EmprestimoParcela;
use App\Models\UserPixKey;
use App\Models\WhatsappDispatchLog;
use App\Models\WhatsappLine;
use App\Services\WhatsAppGatewayService;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

class SendWhatsAppInstallmentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public function __construct(
        public readonly int $dispatchLogId,
        public readonly string $phone = '',
    ) {
        $log = WhatsappDispatchLog::find($dispatchLogId);
        if ($log?->session_key) {
            $this->onQueue("wa-{$log->session_key}");
        }
    }

    public function middleware(): array
    {
        $log = WhatsappDispatchLog::find($this->dispatchLogId);
        $key = $log?->session_key ?? 'default';

        return [(new WithoutOverlapping("wa-send-{$key}"))->releaseAfter(30)];
    }

    public function handle(WhatsAppGatewayService $gateway): void
    {
        $log = WhatsappDispatchLog::find($this->dispatchLogId);
        if (!$log || $log->status === 'SENT') {
            return;
        }

        $phone = preg_replace('/\D/', '', $this->phone ?: (string) ($log->phone ?? ''));
        if ($phone === '') {
            $log->forceFill([
                'status' => 'FAILED',
                'error' => 'Telefone de destino ausente.',
            ])->save();
            return;
        }

        $line = WhatsappLine::where('session_key', $log->session_key)->first();
        if (!$line) {
            $log->forceFill([
                'status' => 'FAILED',
                'error' => 'Linha de WhatsApp não encontrada.',
            ])->save();
            return;
        }

        $gateway->syncStatus($line);
        $line->refresh();

        if ($line->status !== 'connected') {
            $log->forceFill([
                'status' => 'WAITING_SESSION',
                'error' => $line->last_error ?: "Sessão em estado {$line->status}.",
            ])->save();

            $this->attempts = max(0, $this->attempts - 1);
            $this->release(300);
            return;
        }

        $parcelaId = $log->installment_id ?? $log->emprestimo_parcela_id;
        $message = trim((string) $log->rendered_message);
        if ($message === '' && $parcelaId) {
            $parcela = EmprestimoParcela::with('emprestimo.cliente')->find($parcelaId);
            if ($parcela) {
                $message = self::buildOverdueMessage($parcela);
                $log->forceFill(['rendered_message' => $message])->save();
            }
        }

        if ($message === '') {
            $log->forceFill([
                'status' => 'FAILED',
                'error' => 'Mensagem vazia para envio.',
            ])->save();
            return;
        }

        $result = $gateway->sendMessage(
            $line->session_key,
            $phone,
            $message
        );

        if ($result['ok']) {
            $log->forceFill([
                'status' => 'SENT',
                'sent_at' => now(),
                'error' => null,
            ])->save();
            return;
        }

        if ($result['code'] === 'SESSION_NOT_CONNECTED') {
            $line->forceFill(['status' => 'disconnected'])->save();
            $log->forceFill([
                'status' => 'WAITING_SESSION',
                'error' => 'Sessão desconectada durante o envio.',
            ])->save();
            $this->attempts = max(0, $this->attempts - 1);
            $this->release(300);
            return;
        }

        if ($result['code'] === 'INVALID_WHATSAPP_NUMBER') {
            $log->forceFill([
                'status' => 'FAILED',
                'error' => 'Número inválido no WhatsApp.',
            ])->save();
            return;
        }

        $log->forceFill([
            'status' => 'FAILED',
            'error' => $result['error'] ?? $result['code'],
        ])->save();

        $this->release(60);
    }

    /**
     * Percorre parcelas em atraso, cria os logs e enfileira este mesmo Job.
     *
     * @return array{queued: array<int, array<string, mixed>>, skipped: array<int, array<string, mixed>>}
     */
    public static function dispatchOverdueInstallments(?int $userId = null, bool $dryRun = false): array
    {
        $today = CarbonImmutable::today();
        $pixByUser = UserPixKey::query()->pluck('chave_pix', 'user_id');

        $linesByUser = WhatsappLine::query()
            ->where('status', 'connected')
            ->with('contact')
            ->orderByDesc('id')
            ->get()
            ->groupBy(fn (WhatsappLine $line) => $line->contact?->user_id);

        $query = EmprestimoParcela::query()
            ->with(['emprestimo.cliente'])
            ->whereDate('vencimento', '<', $today)
            ->whereNotIn('status', ['pago', 'cancelado', 'baixado'])
            ->orderBy('vencimento');

        if ($userId !== null) {
            $query->whereHas('emprestimo.cliente', fn ($q) => $q->where('user_id', $userId));
        }

        $queued = [];
        $skipped = [];

        foreach ($query->get() as $parcela) {
            if ($parcela->saldo_restante <= 0) {
                continue;
            }

            $cliente = $parcela->emprestimo?->cliente;
            $phone = self::resolveClientePhone($cliente);
            if (!$phone) {
                $skipped[] = ['parcela_id' => $parcela->id, 'reason' => 'MISSING_PHONE'];
                continue;
            }

            $ownerId = $cliente?->user_id;
            /** @var WhatsappLine|null $line */
            $line = $ownerId ? ($linesByUser->get($ownerId)?->first()) : null;
            if (!$line) {
                $skipped[] = [
                    'parcela_id' => $parcela->id,
                    'phone' => $phone,
                    'reason' => 'NO_CONNECTED_LINE',
                ];
                continue;
            }

            $chavePix = (string) ($ownerId ? ($pixByUser->get($ownerId) ?? '') : '');
            $message = self::buildOverdueMessage($parcela, $chavePix, $today);
            $mora = self::resolveMoraAmount($parcela, $today);

            if ($dryRun) {
                $queued[] = [
                    'parcela_id' => $parcela->id,
                    'cliente' => $cliente?->nome_completo ?? 'Cliente',
                    'phone' => $phone,
                    'session_key' => $line->session_key,
                    'mora' => $mora,
                    'message' => $message,
                ];
                continue;
            }

            $idempotencyKey = Str::limit(
                "dispatch:{$line->session_key}:{$parcela->id}:OVERDUE:" . now()->format('YmdHis') . ':' . Str::lower(Str::random(6)),
                120,
                ''
            );

            $log = WhatsappDispatchLog::create([
                'installment_id' => $parcela->id,
                'session_key' => $line->session_key,
                'category' => 'OVERDUE',
                'idempotency_key' => $idempotencyKey,
                'rendered_message' => $message,
                'status' => 'PENDING',
                'scheduled_for' => now(),
            ]);

            self::dispatch($log->id, $phone);

            $queued[] = [
                'dispatch_log_id' => $log->id,
                'parcela_id' => $parcela->id,
                'cliente' => $cliente?->nome_completo ?? 'Cliente',
                'phone' => $phone,
                'session_key' => $line->session_key,
                'mora' => $mora,
            ];
        }

        return ['queued' => $queued, 'skipped' => $skipped];
    }

    public static function buildOverdueMessage(
        EmprestimoParcela $parcela,
        string $chavePix = '',
        ?CarbonImmutable $today = null,
    ): string {
        $today ??= CarbonImmutable::today();
        $clienteNome = $parcela->emprestimo?->cliente?->nome_completo ?? 'Cliente';
        $vencimento = $parcela->vencimento?->format('d/m/Y') ?? '-';
        $diasAtraso = $parcela->vencimento ? $parcela->vencimento->diffInDays($today) : 0;

        $saldoRestante = (float) $parcela->saldo_restante;
        $mora = self::resolveMoraAmount($parcela, $today);
        $totalAtualizado = $saldoRestante + $mora;

        $valorFormatado = number_format($saldoRestante, 2, ',', '.');
        $moraFormatada = number_format($mora, 2, ',', '.');
        $totalFormatado = number_format($totalAtualizado, 2, ',', '.');

        $linhas = [
            "Olá, *{$clienteNome}*!",
            '',
            "Identificamos a parcela *#{$parcela->numero}* em atraso referente ao seu contrato.",
            "• Vencimento: *{$vencimento}*",
            "• Valor em aberto: *R$ {$valorFormatado}*",
            "• Mora: *R$ {$moraFormatada}*",
            "• Total atualizado: *R$ {$totalFormatado}*",
            "• Dias em atraso: *{$diasAtraso}* dia(s)",
        ];

        if (trim($chavePix) !== '') {
            $linhas[] = "• Chave Pix: *{$chavePix}*";
        }

        $linhas[] = '';
        $linhas[] = 'Caso já tenha realizado o pagamento, por favor desconsidere esta mensagem.';

        return implode("\n", $linhas);
    }

    private static function resolveMoraAmount(EmprestimoParcela $parcela, CarbonImmutable $today): float
    {
        foreach (['mora', 'valor_mora', 'juros_mora', 'encargos_mora'] as $attr) {
            $raw = $parcela->getAttribute($attr);
            if ($raw !== null && $raw !== '') {
                return max(0.0, (float) $raw);
            }
        }

        return 0.0;
    }

    private static function resolveClientePhone(?Cliente $cliente): ?string
    {
        if (!$cliente) {
            return null;
        }

        for ($i = 1; $i <= 5; $i++) {
            $rawPhone = preg_replace('/\D/', '', (string) ($cliente->{"telefone_{$i}"} ?? ''));
            if ($rawPhone === '') {
                continue;
            }

            $ddi = preg_replace('/\D/', '', (string) ($cliente->{"telefone_{$i}_ddi"} ?? '55'));
            $ddi = $ddi !== '' ? $ddi : '55';

            if (str_starts_with($rawPhone, $ddi) && strlen($rawPhone) > 11) {
                return $rawPhone;
            }

            return $ddi . $rawPhone;
        }

        return null;
    }
}