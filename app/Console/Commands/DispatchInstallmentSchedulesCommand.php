<?php

namespace App\Console\Commands;

use App\Jobs\SendWhatsAppInstallmentJob;
use App\Models\EmprestimoParcela;
use App\Models\UserPixKey;
use App\Models\WhatsappAutomation;
use App\Models\WhatsappDispatchLog;
use App\Services\MessageTemplateRenderer;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DispatchInstallmentSchedulesCommand extends Command
{
    protected $signature = 'whatsapp:dispatch-schedules {--automation_id=} {--force}';
    protected $description = 'Enfileira mensagens dinâmicas de parcelas vencidas e vencendo hoje';

    public function handle(MessageTemplateRenderer $renderer): int
    {
        $query = WhatsappAutomation::query()
            ->with(['line', 'user'])
            ->where('active', true);

        if ($id = $this->option('automation_id')) {
            $query->where('id', (int) $id);
        }

        $automations = $query->get();
        if ($automations->isEmpty()) {
            return self::SUCCESS;
        }

        $userIds = $automations->pluck('user_id')->filter()->unique()->values();
        $pixByUser = UserPixKey::query()
            ->whereIn('user_id', $userIds)
            ->whereNotNull('chave_pix')
            ->where('chave_pix', '!=', '')
            ->orderByDesc('id')
            ->get()
            ->groupBy('user_id')
            ->map(fn ($rows) => $rows->first());

        foreach ($automations as $automation) {
            $line = $automation->line;
            if (!$line || !$line->session_key) {
                continue;
            }

            $tz = $automation->timezone ?: 'America/Cuiaba';
            $nowLocal = Carbon::now($tz);
            $targetTime = substr((string) $automation->start_time, 0, 5);

            if (!$this->option('force') && $nowLocal->format('H:i') !== $targetTime) {
                continue;
            }

            $today = $nowLocal->toDateString();
            $todayImmutable = CarbonImmutable::parse($today, $tz);

            $rows = DB::table('emprestimo_parcelas as p')
                ->join('emprestimos as e', 'e.id', '=', 'p.emprestimo_id')
                ->join('clientes as c', 'c.id', '=', 'e.cliente_id')
                ->where('c.user_id', $automation->user_id)
                ->whereIn('p.status', ['pendente', 'atrasado', 'parcial'])
                ->where(function ($q) use ($automation, $today) {
                    if ($automation->include_due_today) {
                        $q->orWhereDate('p.vencimento', '=', $today);
                    }
                    if ($automation->include_overdue) {
                        $q->orWhereDate('p.vencimento', '<', $today);
                    }
                })
                ->select([
                    'p.id as parcela_id',
                    'p.numero as parcela_numero',
                    'p.vencimento',
                    'p.valor',
                    'p.valor_pago',
                    'p.desconto',
                    'c.nome_completo as cliente_nome',
                    'c.telefone_1_ddi',
                    'c.telefone_1',
                ])
                ->orderBy('p.vencimento')
                ->get();

            if ($rows->isEmpty()) {
                continue;
            }

            $parcelaIds = $rows->pluck('parcela_id')->filter()->unique()->values();
            $parcelasById = EmprestimoParcela::with(['emprestimo.cliente', 'emprestimo.parcelas'])
                ->whereIn('id', $parcelaIds)
                ->get()
                ->keyBy('id');

            $pixModel = $automation->user_id ? $pixByUser->get($automation->user_id) : null;
            $pixData = $this->formatPixData($pixModel);

            $accumulatedDelay = 0;
            $minDelay = max(1, (int) $automation->delay_min_sec);
            $maxDelay = max($minDelay, (int) $automation->delay_max_sec);

            foreach ($rows as $row) {
                $dueDate = Carbon::parse($row->vencimento, $tz)->startOfDay();
                $todayStart = $nowLocal->copy()->startOfDay();

                if ($dueDate->lt($todayStart)) {
                    $category = 'OVERDUE';
                    $diasAtraso = $dueDate->diffInDays($todayStart);
                } elseif ($dueDate->eq($todayStart)) {
                    $category = 'DUE_TODAY';
                    $diasAtraso = 0;
                } else {
                    continue;
                }

                $valorAberto = max(0.0, (float) $row->valor - (float) $row->valor_pago - (float) $row->desconto);
                $parcela = $parcelasById->get($row->parcela_id);
                $templateKey = (string) ($automation->template_key ?: 'detalhada');

                if ($parcela && in_array($templateKey, ['detalhada', 'completa', 'default', ''], true)) {
                    $renderedMessage = SendWhatsAppInstallmentJob::buildOverdueMessage(
                        $parcela,
                        $pixData,
                        $todayImmutable
                    );
                } else {
                    $renderedMessage = $renderer->render($templateKey, [
                        'cliente_nome' => $row->cliente_nome,
                        'parcela_numero' => $row->parcela_numero,
                        'valor' => $valorAberto,
                        'vencimento' => $dueDate,
                        'category' => $category,
                        'dias_atraso' => $diasAtraso,
                        'pix_key' => $pixData['chave_pix'] !== '' ? $pixData['chave_pix'] : null,
                        'pix_banco' => $pixData['banco'] !== '' ? $pixData['banco'] : null,
                        'pix_tipo' => $pixData['tipo'] !== '' ? $pixData['tipo'] : null,
                    ]);
                }

                $idempotencyKey = "auto-{$automation->id}-p-{$row->parcela_id}-{$category}-{$today}";

                $log = WhatsappDispatchLog::firstOrCreate(
                    ['idempotency_key' => $idempotencyKey],
                    [
                        'automation_id' => $automation->id,
                        'installment_id' => $row->parcela_id,
                        'session_key' => $line->session_key,
                        'category' => $category,
                        'status' => 'PENDING',
                        'scheduled_for' => $nowLocal->copy()->addSeconds($accumulatedDelay)->utc(),
                        'rendered_message' => $renderedMessage,
                    ]
                );

                if ($log->wasRecentlyCreated) {
                    $phone = preg_replace('/\D/', '', (string) $row->telefone_1);
                    $ddi = preg_replace('/\D/', '', (string) ($row->telefone_1_ddi ?: '55'));
                    $fullPhone = str_starts_with($phone, $ddi) ? $phone : "{$ddi}{$phone}";

                    SendWhatsAppInstallmentJob::dispatch($log->id, $fullPhone, (string) $line->session_key)
                        ->delay(now()->addSeconds($accumulatedDelay));

                    $accumulatedDelay += random_int($minDelay, $maxDelay);
                }
            }
        }

        return self::SUCCESS;
    }

    /**
     * @return array{banco: string, tipo: string, chave_pix: string}
     */
    private function formatPixData(?UserPixKey $pixModel): array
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
}