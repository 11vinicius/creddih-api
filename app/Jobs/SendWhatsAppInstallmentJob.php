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
    public int $timeout = 120;

    public function __construct(
        public readonly int $dispatchLogId,
        public readonly string $phone = '',
        public readonly string $sessionKey = '',
    ) {
        $resolvedKey = $this->sessionKey !== ''
            ? $this->sessionKey
            : (string) (WhatsappDispatchLog::whereKey($dispatchLogId)->value('session_key') ?? '');

        if ($resolvedKey !== '') {
            $this->onQueue("wa-{$resolvedKey}");
        }
    }

    public function middleware(): array
    {
        $key = $this->resolveSessionKey();

        return [
            (new WithoutOverlapping("wa-send-{$key}"))
                ->releaseAfter(45)
                ->expireAfter(180),
        ];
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

        $sessionKey = $this->sessionKey ?: (string) $log->session_key;
        $line = WhatsappLine::with('contact')->where('session_key', $sessionKey)->first();
        if (!$line) {
            $log->forceFill([
                'status' => 'FAILED',
                'error' => 'Linha de WhatsApp não encontrada.',
            ])->save();
            return;
        }

        try {
            $gateway->syncStatus($line);
        } catch (\Throwable $e) {
            $this->handleTransientGatewayError($log, $line, 'Falha ao sincronizar sessão: ' . $e->getMessage(), 120);
            return;
        }

        $line->refresh();

        if ($line->status !== 'connected') {
            $log->forceFill([
                'status' => 'WAITING_SESSION',
                'error' => $line->last_error ?: "Sessão em estado {$line->status}.",
            ])->save();

            $this->release(300);
            return;
        }

        $parcelaId = $log->installment_id ?? $log->emprestimo_parcela_id;
        $message = trim((string) $log->rendered_message);
        if ($message === '' && $parcelaId) {
            $parcela = EmprestimoParcela::with(['emprestimo.cliente', 'emprestimo.parcelas'])->find($parcelaId);
            if ($parcela) {
                $ownerId = $parcela->emprestimo?->cliente?->user_id ?? $line->contact?->user_id;
                $pixData = self::resolveUserPixData($ownerId ? (int) $ownerId : null);
                $message = self::buildOverdueMessage($parcela, $pixData);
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

        try {
            $result = $gateway->sendMessage(
                $line->session_key,
                $phone,
                $message
            );
        } catch (\Throwable $e) {
            $this->handleTransientGatewayError($log, $line, $e->getMessage(), 90);
            return;
        }

        if (!empty($result['ok'])) {
            $log->forceFill([
                'status' => 'SENT',
                'sent_at' => now(),
                'error' => null,
            ])->save();
            return;
        }

        $code = (string) ($result['code'] ?? 'UNKNOWN_ERROR');
        $errorText = (string) ($result['error'] ?? $code);

        if ($code === 'SESSION_NOT_CONNECTED') {
            $line->forceFill(['status' => 'disconnected'])->save();
            $log->forceFill([
                'status' => 'WAITING_SESSION',
                'error' => 'Sessão desconectada durante o envio.',
            ])->save();
            $this->release(300);
            return;
        }

        if ($code === 'INVALID_WHATSAPP_NUMBER') {
            $log->forceFill([
                'status' => 'FAILED',
                'error' => 'Número inválido no WhatsApp.',
            ])->save();
            return;
        }

        if ($this->isDetachedFrameOrNavigationError($errorText)) {
            $this->handleTransientGatewayError($log, $line, $errorText, 90);
            return;
        }

        $log->forceFill([
            'status' => 'FAILED',
            'error' => $errorText,
        ])->save();

        $this->release($this->backoffSeconds());
    }

    private function handleTransientGatewayError(
        WhatsappDispatchLog $log,
        WhatsappLine $line,
        string $errorText,
        int $baseDelay,
    ): void {
        $isLastAttempt = $this->attempts() >= $this->tries;

        if ($isLastAttempt) {
            $line->forceFill(['status' => 'disconnected'])->save();
            $log->forceFill([
                'status' => 'FAILED',
                'error' => Str::limit($errorText, 500),
            ])->save();
            return;
        }

        $log->forceFill([
            'status' => 'WAITING_SESSION',
            'error' => Str::limit("Sessão instável/frame destacado: {$errorText}", 500),
        ])->save();

        $this->release($this->backoffSeconds($baseDelay));
    }

    private function backoffSeconds(int $base = 60): int
    {
        $attempt = max(1, $this->attempts());
        return min(600, $base * $attempt);
    }

    private function isDetachedFrameOrNavigationError(string $error): bool
    {
        $needle = Str::lower($error);

        return str_contains($needle, 'detached frame')
            || str_contains($needle, 'target closed')
            || str_contains($needle, 'execution context was destroyed')
            || str_contains($needle, 'frame was detached')
            || str_contains($needle, 'session closed');
    }

    private function resolveSessionKey(): string
    {
        if ($this->sessionKey !== '') {
            return $this->sessionKey;
        }

        $key = (string) (WhatsappDispatchLog::whereKey($this->dispatchLogId)->value('session_key') ?? '');

        return $key !== '' ? $key : 'default';
    }

    /**
     * Percorre parcelas em atraso, cria os logs e enfileira este mesmo Job.
     *
     * @return array{queued: array<int, array<string, mixed>>, skipped: array<int, array<string, mixed>>}
     */
    public static function dispatchOverdueInstallments(?int $userId = null, bool $dryRun = false): array
    {
        $today = CarbonImmutable::today();

        $pixByUser = UserPixKey::query()
            ->whereNotNull('chave_pix')
            ->where('chave_pix', '!=', '')
            ->orderByDesc('id')
            ->get()
            ->groupBy('user_id')
            ->map(fn ($rows) => $rows->first());

        $linesByUser = WhatsappLine::query()
            ->where('status', 'connected')
            ->with('contact')
            ->orderByDesc('id')
            ->get()
            ->groupBy(fn (WhatsappLine $line) => $line->contact?->user_id);

        $query = EmprestimoParcela::query()
            ->with(['emprestimo.cliente', 'emprestimo.parcelas'])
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

            /** @var UserPixKey|null $pixModel */
            $pixModel = $ownerId ? $pixByUser->get($ownerId) : null;
            $pixData = self::formatPixData($pixModel);
            $message = self::buildOverdueMessage($parcela, $pixData, $today);
            $mora = self::resolveMoraAmount($parcela, $today);

            if ($dryRun) {
                $queued[] = [
                    'parcela_id' => $parcela->id,
                    'cliente' => $cliente?->nome_completo ?? 'Cliente',
                    'phone' => $phone,
                    'session_key' => $line->session_key,
                    'mora' => $mora,
                    'chave_pix' => $pixData['chave_pix'] !== '' ? $pixData['chave_pix'] : null,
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

            self::dispatch($log->id, $phone, (string) $line->session_key);

            $queued[] = [
                'dispatch_log_id' => $log->id,
                'parcela_id' => $parcela->id,
                'cliente' => $cliente?->nome_completo ?? 'Cliente',
                'phone' => $phone,
                'session_key' => $line->session_key,
                'mora' => $mora,
                'chave_pix' => $pixData['chave_pix'] !== '' ? $pixData['chave_pix'] : null,
            ];
        }

        return ['queued' => $queued, 'skipped' => $skipped];
    }

    /**
     * @param  string|array{banco?: string, tipo?: string, chave_pix?: string}  $pix
     */
    public static function buildOverdueMessage(
        EmprestimoParcela $parcela,
        string|array $pix = '',
        ?CarbonImmutable $today = null,
    ): string {
        $today ??= CarbonImmutable::today();
        $emprestimo = $parcela->emprestimo;
        $clienteNome = trim((string) ($emprestimo?->cliente?->nome_completo ?? 'Cliente'));
        $rawContrato = (string) (
            $emprestimo?->getAttribute('codigo')
            ?? $emprestimo?->getAttribute('numero_contrato')
            ?? $emprestimo?->getAttribute('numero')
            ?? "#{$parcela->emprestimo_id}"
        );
        $contratoCodigo = str_starts_with($rawContrato, '#') ? $rawContrato : "#{$rawContrato}";

        $parcelasContrato = $emprestimo?->relationLoaded('parcelas')
            ? $emprestimo->parcelas
            : collect([$parcela]);

        $totalParcelas = max(1, $parcelasContrato->count());
        $parcelasPagas = $parcelasContrato->filter(
            fn (EmprestimoParcela $p) => in_array(Str::lower((string) $p->status), ['pago', 'baixado'], true)
        )->count();
        $parcelasRestantes = max(0, $totalParcelas - $parcelasPagas);

        $vencimento = $parcela->vencimento?->format('d/m/Y') ?? '-';
        $diasAtraso = ($parcela->vencimento && $parcela->vencimento->lt($today))
            ? $parcela->vencimento->diffInDays($today)
            : 0;
        $numeroParcela = str_pad((string) ($parcela->numero ?? $parcela->id), 2, '0', STR_PAD_LEFT);

        $valorOriginal = max(0.0, (float) ($parcela->valor ?? $parcela->saldo_restante));
        $multa = self::resolveMultaAmount($parcela);
        $mora = self::resolveMoraAmount($parcela, $today);
        $totalJuros = $multa + $mora;
        $totalPagar = max((float) $parcela->saldo_restante, $valorOriginal) + $totalJuros;

        $pixData = is_array($pix)
            ? [
                'banco' => trim((string) ($pix['banco'] ?? '')),
                'tipo' => trim((string) ($pix['tipo'] ?? 'CHAVE_ALEATORIA')),
                'chave_pix' => trim((string) ($pix['chave_pix'] ?? '')),
            ]
            : [
                'banco' => '',
                'tipo' => 'CHAVE_ALEATORIA',
                'chave_pix' => trim($pix),
            ];

        $linhas = [
            "Olá *{$clienteNome}*! 👋",
            '',
        ];

        if ($pixData['chave_pix'] !== '') {
            $linhas[] = '💳 *Chave PIX para pagamento*';
            if ($pixData['banco'] !== '') {
                $linhas[] = "Banco: {$pixData['banco']}";
            }
            $tipoLabel = $pixData['tipo'] !== '' ? $pixData['tipo'] : 'CHAVE_PIX';
            $linhas[] = "*{$tipoLabel}:* {$pixData['chave_pix']}";
            $linhas[] = '';
        }

        $linhas = [
            ...$linhas,
            "📄 *CONTRATO:* {$contratoCodigo}",
            '💰 *TOTAL A PAGAR AGORA: ' . self::formatBrl($totalPagar) . '*',
            '',
            '📊 *SITUAÇÃO DAS PARCELAS*',
            "├ Parcelas pagas: *{$parcelasPagas}/{$totalParcelas}*",
            "└ Parcelas restantes: *{$parcelasRestantes}*",
            '',
            '🚨 *PARCELAS EM ATRASO (1)*',
            '━━━━━━━━━━━━━━━━━━━━━',
            "🔴 *#{$numeroParcela}* | {$vencimento}",
            "   ⏰ {$diasAtraso} dia(s) de atraso",
            '   ┌─ Valor Original: ' . self::formatBrl($valorOriginal),
            '   ├─ ➕ Multa: ' . self::formatBrl($multa),
            '   ├─ ➕ Mora: ' . self::formatBrl($mora),
            '   ├─ 💵 Total Juros: ' . self::formatBrl($totalJuros),
            '   └─ 💰 *TOTAL A PAGAR: ' . self::formatBrl($totalPagar) . '*',
            '',
            '💵 *Subtotal atrasado: ' . self::formatBrl($totalPagar) . '*',
            '💵 *Total de juros: ' . self::formatBrl($totalJuros) . '*',
            '',
            '💰 *TOTAL A PAGAR AGORA: ' . self::formatBrl($totalPagar) . '*',
            '',
            'Qualquer dúvida, estamos à disposição! 😊',
        ];

        return implode("\n", $linhas);
    }

    /**
     * @return array{banco: string, tipo: string, chave_pix: string}
     */
    private static function resolveUserPixData(?int $userId): array
    {
        if (!$userId) {
            return ['banco' => '', 'tipo' => 'CHAVE_ALEATORIA', 'chave_pix' => ''];
        }

        $pixModel = UserPixKey::query()
            ->where('user_id', $userId)
            ->whereNotNull('chave_pix')
            ->where('chave_pix', '!=', '')
            ->orderByDesc('id')
            ->first();

        return self::formatPixData($pixModel);
    }

    /**
     * @return array{banco: string, tipo: string, chave_pix: string}
     */
    private static function formatPixData(?UserPixKey $pixModel): array
    {
        if (!$pixModel) {
            return ['banco' => '', 'tipo' => 'CHAVE_ALEATORIA', 'chave_pix' => ''];
        }

        $banco = trim((string) (
            $pixModel->getAttribute('banco')
            ?? $pixModel->getAttribute('instituicao')
            ?? $pixModel->getAttribute('titular')
            ?? ''
        ));

        $tipo = Str::upper(trim((string) (
            $pixModel->getAttribute('tipo_chave')
            ?? $pixModel->getAttribute('tipo')
            ?? 'CHAVE_ALEATORIA'
        )));

        return [
            'banco' => $banco,
            'tipo' => $tipo !== '' ? $tipo : 'CHAVE_ALEATORIA',
            'chave_pix' => trim((string) $pixModel->chave_pix),
        ];
    }

    private static function formatBrl(float $value): string
    {
        return number_format(max(0.0, $value), 2, ',', '.');
    }

    private static function resolveMultaAmount(EmprestimoParcela $parcela): float
    {
        foreach (['multa', 'valor_multa'] as $attr) {
            $raw = $parcela->getAttribute($attr);
            if ($raw !== null && $raw !== '') {
                return max(0.0, (float) $raw);
            }
        }

        return 0.0;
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