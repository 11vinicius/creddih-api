<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SendWhatsAppInstallmentJob;
use App\Models\Cliente;
use App\Models\EmprestimoParcela;
use App\Models\UserPixKey;
use App\Models\WhatsappDispatchLog;
use App\Models\WhatsappLine;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class WhatsAppAutomacaoController extends Controller
{
    public function disparar(Request $request): JsonResponse
    {
        $data = $request->validate([
            'instancia_id' => ['nullable'],
            'session_key' => ['nullable', 'string'],
            'modelo' => ['nullable', 'string', 'in:detalhada,resumida,resumida_2,pix'],
            'parcela_ids' => ['required', 'array', 'min:1'],
            'parcela_ids.*' => ['integer'],
            'itens' => ['nullable', 'array'],
        ]);

        $line = $this->resolveLine(
            $data['session_key'] ?? null,
            $data['instancia_id'] ?? null,
        );

        if (!$line) {
            return response()->json([
                'message' => 'Linha de WhatsApp não encontrada.',
            ], 404);
        }

        $modelo = $data['modelo'] ?? 'detalhada';
        $today = CarbonImmutable::today();
        $automationId = $this->resolveAutomationId($line);

        $parcelas = EmprestimoParcela::query()
            ->with(['emprestimo.cliente', 'emprestimo.parcelas'])
            ->whereIn('id', $data['parcela_ids'])
            ->whereDate('vencimento', '<=', $today)
            ->whereNotIn('status', ['pago', 'cancelado', 'baixado'])
            ->get();

        $ownerIds = $parcelas
            ->map(fn (EmprestimoParcela $p) => $p->emprestimo?->cliente?->user_id)
            ->filter()
            ->unique()
            ->values();

        $pixByUser = UserPixKey::query()
            ->whereIn('user_id', $ownerIds)
            ->whereNotNull('chave_pix')
            ->where('chave_pix', '!=', '')
            ->orderByDesc('id')
            ->get()
            ->groupBy('user_id')
            ->map(fn ($rows) => $rows->first());

        $hasAutomationId = Schema::hasColumn('whatsapp_dispatch_logs', 'automation_id');
        $hasScheduledFor = Schema::hasColumn('whatsapp_dispatch_logs', 'scheduled_for');

        $logs = [];
        $queuedCount = 0;

        foreach ($parcelas as $parcela) {
            if ($parcela->saldo_restante <= 0) {
                continue;
            }

            $cliente = $parcela->emprestimo?->cliente;
            $phone = $this->resolveClientePhone($cliente);
            $clienteNome = $cliente?->nome_completo ?? 'Cliente';
            $pixModel = $cliente?->user_id ? $pixByUser->get($cliente->user_id) : null;
            $pixData = $this->buildPixPayload($pixModel);
            $chavePix = $pixData['chave_pix'];

            $category = ($parcela->vencimento && $parcela->vencimento->lt($today))
                ? 'OVERDUE'
                : 'DUE_TODAY';

            $message = $this->renderMessage(
                modelo: $modelo,
                parcela: $parcela,
                clienteNome: $clienteNome,
                chavePix: $chavePix,
                today: $today,
                pixData: $pixData,
            );

            $idempotencyKey = Str::limit(
                "dispatch:{$line->session_key}:{$parcela->id}:{$category}:" . now()->format('YmdHis') . ':' . Str::lower(Str::random(6)),
                120,
                ''
            );

            if (!$phone) {
                $payload = [
                    'installment_id' => $parcela->id,
                    'session_key' => $line->session_key,
                    'category' => $category,
                    'idempotency_key' => $idempotencyKey,
                    'rendered_message' => $message,
                    'status' => 'FAILED',
                    'error' => 'Telefone do cliente não encontrado.',
                ];

                if ($hasAutomationId && $automationId !== null) {
                    $payload['automation_id'] = $automationId;
                }

                $log = WhatsappDispatchLog::create($payload);

                $logs[] = [
                    'id' => $log->id,
                    'parcela_id' => $parcela->id,
                    'cliente' => $clienteNome,
                    'phone' => null,
                    'status' => $log->status,
                    'error' => $log->error,
                ];
                continue;
            }

            $payload = [
                'installment_id' => $parcela->id,
                'session_key' => $line->session_key,
                'category' => $category,
                'idempotency_key' => $idempotencyKey,
                'rendered_message' => $message,
                'status' => 'PENDING',
            ];

            if ($hasAutomationId && $automationId !== null) {
                $payload['automation_id'] = $automationId;
            }

            if ($hasScheduledFor) {
                $payload['scheduled_for'] = now();
            }

            $log = WhatsappDispatchLog::create($payload);

            SendWhatsAppInstallmentJob::dispatch($log->id, $phone, (string) $line->session_key);
            $queuedCount++;

            $logs[] = [
                'id' => $log->id,
                'parcela_id' => $parcela->id,
                'cliente' => $clienteNome,
                'phone' => $phone,
                'status' => $log->status,
            ];
        }

        return response()->json([
            'message' => "Disparo iniciado para {$queuedCount} cobrança(s).",
            'queued_count' => $queuedCount,
            'logs' => $logs,
        ]);
    }

    public function logs(Request $request): JsonResponse
    {
        $query = WhatsappDispatchLog::query()->latest('id');

        if ($request->filled('session_key')) {
            $query->where('session_key', (string) $request->input('session_key'));
        } elseif ($request->filled('instancia_id')) {
            $line = WhatsappLine::find((int) $request->input('instancia_id'));
            if ($line?->session_key) {
                $query->where('session_key', $line->session_key);
            }
        }

        $rows = $query->limit(100)->get();
        $parcelaIds = $rows->pluck('installment_id')->filter()->unique()->values();

        $parcelasById = EmprestimoParcela::with('emprestimo.cliente')
            ->whereIn('id', $parcelaIds)
            ->get()
            ->keyBy('id');

        $logs = $rows->map(function (WhatsappDispatchLog $log) use ($parcelasById) {
            $parcela = $parcelasById->get($log->installment_id);
            $cliente = $parcela?->emprestimo?->cliente;

            return [
                'id' => $log->id,
                'parcela_id' => $log->installment_id,
                'cliente' => $cliente?->nome_completo ?? 'Cliente',
                'phone' => $this->resolveClientePhone($cliente),
                'category' => $log->category,
                'status' => $log->status,
                'error' => $log->error,
                'sent_at' => $log->sent_at,
                'created_at' => $log->created_at,
            ];
        });

        return response()->json([
            'logs' => $logs,
        ]);
    }

    private function resolveAutomationId(WhatsappLine $line): ?int
    {
        if (!Schema::hasTable('whatsapp_automations')) {
            return null;
        }

        $id = DB::table('whatsapp_automations')
            ->where('whatsapp_line_id', $line->id)
            ->where('active', true)
            ->orderByDesc('id')
            ->value('id');

        return $id ? (int) $id : null;
    }

    private function resolveLine(?string $sessionKey, mixed $instanciaId): ?WhatsappLine
    {
        if ($sessionKey) {
            $line = WhatsappLine::where('session_key', $sessionKey)->first();
            if ($line) {
                return $line;
            }
        }

        if ($instanciaId !== null && $instanciaId !== '') {
            return WhatsappLine::find($instanciaId);
        }

        return null;
    }

    private function resolveClientePhone(?Cliente $cliente): ?string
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

    /**
     * @return array{banco: string, tipo: string, chave_pix: string}
     */
    private function buildPixPayload(?UserPixKey $pixModel): array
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

    /**
     * @param  array{banco?: string, tipo?: string, chave_pix?: string}  $pixData
     */
    private function renderMessage(
        string $modelo,
        EmprestimoParcela $parcela,
        string $clienteNome,
        string $chavePix,
        CarbonImmutable $today,
        array $pixData = [],
    ): string {
        $vencimento = $parcela->vencimento?->format('d/m/Y') ?? '-';
        $diasAtraso = ($parcela->vencimento && $parcela->vencimento->lt($today))
            ? $parcela->vencimento->diffInDays($today)
            : 0;
        $valorFormatado = number_format((float) $parcela->saldo_restante, 2, ',', '.');
        $numero = $parcela->numero ?? $parcela->id;

        if ($modelo === 'detalhada') {
            $payloadPix = [
                'banco' => trim((string) ($pixData['banco'] ?? '')),
                'tipo' => trim((string) ($pixData['tipo'] ?? 'CHAVE_ALEATORIA')),
                'chave_pix' => $chavePix !== '' ? $chavePix : trim((string) ($pixData['chave_pix'] ?? '')),
            ];

            return SendWhatsAppInstallmentJob::buildOverdueMessage($parcela, $payloadPix, $today);
        }

        return match ($modelo) {
            'resumida' => implode("\n", [
                "Olá, *{$clienteNome}*! Parcela *#{$numero}* em aberto no valor de *R$ {$valorFormatado}* (venc. *{$vencimento}*).",
                'Caso já tenha pago, desconsidere.',
            ]),
            'resumida_2' => implode("\n", [
                "*{$clienteNome}*, lembrete da parcela *#{$numero}* (venc. *{$vencimento}*): *R$ {$valorFormatado}*.",
            ]),
            'pix' => implode("\n", [
                "Olá, *{$clienteNome}*! Parcela *#{$numero}* (venc. *{$vencimento}*): *R$ {$valorFormatado}*.",
                $chavePix !== '' ? "Chave Pix: *{$chavePix}*" : 'Entre em contato para receber a chave Pix.',
            ]),
            default => SendWhatsAppInstallmentJob::buildOverdueMessage($parcela, [
                'banco' => trim((string) ($pixData['banco'] ?? '')),
                'tipo' => trim((string) ($pixData['tipo'] ?? 'CHAVE_ALEATORIA')),
                'chave_pix' => $chavePix !== '' ? $chavePix : trim((string) ($pixData['chave_pix'] ?? '')),
            ], $today),
        };
    }

    public function mensagensEnviadas(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->input('per_page', 50), 1), 200);

        $query = WhatsappDispatchLog::query()
            ->where('status', 'SENT')
            ->latest('sent_at')
            ->latest('id');

        if ($request->filled('session_key')) {
            $query->where('session_key', (string) $request->input('session_key'));
        } elseif ($request->filled('instancia_id')) {
            $line = WhatsappLine::find((int) $request->input('instancia_id'));
            if ($line?->session_key) {
                $query->where('session_key', $line->session_key);
            }
        }

        if ($request->filled('cliente_id')) {
            $clienteId = (int) $request->input('cliente_id');
            $query->whereHas('installment.emprestimo', fn ($q) => $q->where('cliente_id', $clienteId));
        }

        if ($request->filled('data_inicio')) {
            $query->where('sent_at', '>=', $request->input('data_inicio'));
        }

        if ($request->filled('data_fim')) {
            $query->where('sent_at', '<=', $request->input('data_fim'));
        }

        $paginator = $query->paginate($perPage);
        $rows = collect($paginator->items());

        $parcelaIds = $rows->pluck('installment_id')->filter()->unique()->values();
        $parcelasById = EmprestimoParcela::with(['emprestimo.cliente'])
            ->whereIn('id', $parcelaIds)
            ->get()
            ->keyBy('id');

        $items = $rows->map(function (WhatsappDispatchLog $log) use ($parcelasById) {
            $parcela = $parcelasById->get($log->installment_id);
            $emprestimo = $parcela?->emprestimo;
            $cliente = $emprestimo?->cliente;

            return [
                'id' => $log->id,
                'status' => $log->status,
                'category' => $log->category,
                'session_key' => $log->session_key,
                'sent_at' => $log->sent_at,
                'created_at' => $log->created_at,
                'message' => $log->rendered_message,
                'installment_id' => $log->installment_id,
                'parcela_numero' => $parcela?->numero,
                'contrato_id' => $emprestimo?->id,
                'contrato_codigo' => $emprestimo?->codigo ?? $emprestimo?->numero_contrato,
                'cliente' => [
                    'id' => $cliente?->id,
                    'nome' => $cliente?->nome_completo ?? 'Cliente',
                    'telefone' => $this->resolveClientePhone($cliente),
                ],
            ];
        })->values();

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }
}