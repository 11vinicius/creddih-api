<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use App\Models\Emprestimo;
use App\Models\EmprestimoParcela;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    private const PARCELA_PENDENTE_STATUS = ['pendente', 'parcial', 'atrasada'];
    private const PARCELA_QUITADA_STATUS = ['pago', 'quitada'];
    private const EMPRESTIMO_APROVADO_STATUS = ['aprovado', 'ativo', 'quitado'];

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'data_inicio' => ['nullable', 'date'],
            'data_fim' => ['nullable', 'date', 'after_or_equal:data_inicio'],
            'aba' => ['nullable', 'in:visao_geral,emprestimos_realizados,receita'],
            'meta_mensal' => ['nullable', 'numeric', 'min:0'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $isAdmin = method_exists($user, 'hasRole') && $user->hasRole('admin');
        $ownerId = $isAdmin ? null : $user->id;

        $hoje = Carbon::today();
        $ontem = $hoje->copy()->subDay();

        $dataFim = isset($validated['data_fim'])
            ? Carbon::parse($validated['data_fim'])->endOfDay()
            : $hoje->copy()->endOfDay();

        $dataInicio = isset($validated['data_inicio'])
            ? Carbon::parse($validated['data_inicio'])->startOfDay()
            : $dataFim->copy()->subDays(29)->startOfDay();

        $aba = $validated['aba'] ?? 'visao_geral';

        // 1. Cards superiores
        $baixasPendentesAtual = $this->parcelasQuery($ownerId)
            ->whereIn('status', self::PARCELA_PENDENTE_STATUS)
            ->count();

        $baixasPendentesAnterior = $this->parcelasQuery($ownerId)
            ->whereIn('status', self::PARCELA_PENDENTE_STATUS)
            ->whereDate('created_at', '<=', $ontem)
            ->count();

        $clientesTotal = $this->clientesQuery($ownerId)->count();
        $clientesAteOntem = $this->clientesQuery($ownerId)
            ->whereDate('created_at', '<=', $ontem)
            ->count();

        // 2. Meta a Bater (gauge)
        $inicioMes = $hoje->copy()->startOfMonth();
        $fimMes = $hoje->copy()->endOfMonth();

        $metaMensal = (float) ($validated['meta_mensal'] ?? config('financeiro.meta_mensal', 20000));

        $receitaMes = (float) $this->parcelasQuery($ownerId)
            ->whereBetween('data_pagamento', [$inicioMes->toDateString(), $fimMes->toDateString()])
            ->sum('valor_pago');

        $receitaHoje = (float) $this->parcelasQuery($ownerId)
            ->whereDate('data_pagamento', $hoje->toDateString())
            ->sum('valor_pago');

        $percentualMeta = $metaMensal > 0
            ? round(($receitaMes / $metaMensal) * 100, 2)
            : 0.0;

        // 3. Resumo financeiro (lucro parcela a parcela paga/quitada)
        $totalInvestido = (float) $this->emprestimosQuery($ownerId)
            ->whereIn('status', self::EMPRESTIMO_APROVADO_STATUS)
            ->sum('valor_principal');

        $totalRecebido = (float) $this->parcelasQuery($ownerId)
            ->sum('valor_pago');

        $parcelasPorEmprestimo = EmprestimoParcela::query()
            ->select('emprestimo_id', DB::raw('COUNT(*) as total_parcelas'))
            ->groupBy('emprestimo_id');

        $totalLucro = (float) $this->parcelasQuery($ownerId)
            ->join('emprestimos as e', 'e.id', '=', 'emprestimo_parcelas.emprestimo_id')
            ->joinSub($parcelasPorEmprestimo, 'pe', fn ($join) => $join->on('pe.emprestimo_id', '=', 'e.id'))
            ->whereIn('emprestimo_parcelas.status', self::PARCELA_QUITADA_STATUS)
            ->selectRaw(
                'COALESCE(SUM(emprestimo_parcelas.valor_pago - (e.valor_principal / NULLIF(pe.total_parcelas, 0))), 0) as lucro'
            )
            ->value('lucro');

        // 4. Série temporal do gráfico
        $serie = $this->montarSerieEstatisticas($ownerId, $aba, $dataInicio, $dataFim);

        return response()->json([
            'periodo' => [
                'data_inicio' => $dataInicio->toDateString(),
                'data_fim' => $dataFim->toDateString(),
                'label' => $dataInicio->translatedFormat('d M') . ' até ' . $dataFim->translatedFormat('d M'),
            ],
            'cards' => [
                'baixas_pendentes' => $this->formatarCard($baixasPendentesAtual, $baixasPendentesAnterior),
                'clientes_cadastrados' => $this->formatarCard($clientesTotal, $clientesAteOntem),
            ],
            'meta_a_bater' => [
                'percentual' => $percentualMeta,
                'meta' => round($metaMensal, 2),
                'receita' => round($receitaMes, 2),
                'hoje' => round($receitaHoje, 2),
            ],
            'resumo_financeiro' => [
                'total_investido' => round($totalInvestido, 2),
                'total_recebido' => round($totalRecebido, 2),
                'total_lucro' => round($totalLucro, 2),
            ],
            'estatisticas' => [
                'aba' => $aba,
                'series' => $serie,
            ],
        ]);
    }

    private function clientesQuery(?int $ownerId)
    {
        return Cliente::query()
            ->when($ownerId !== null, fn ($q) => $q->where('user_id', $ownerId));
    }

    private function emprestimosQuery(?int $ownerId)
    {
        return Emprestimo::query()
            ->when($ownerId !== null, function ($q) use ($ownerId) {
                $q->whereHas('cliente', fn ($c) => $c->where('user_id', $ownerId));
            });
    }

    private function parcelasQuery(?int $ownerId)
    {
        return EmprestimoParcela::query()
            ->when($ownerId !== null, function ($q) use ($ownerId) {
                $q->whereHas('emprestimo.cliente', fn ($c) => $c->where('user_id', $ownerId));
            });
    }

    private function formatarCard(int|float $atual, int|float $anterior): array
    {
        if ($anterior == 0) {
            $variacao = $atual > 0 ? 100.0 : 0.0;
        } else {
            $variacao = round((($atual - $anterior) / $anterior) * 100, 2);
        }

        return [
            'valor' => $atual,
            'variacao_percentual' => abs($variacao),
            'tendencia' => $variacao >= 0 ? 'up' : 'down',
        ];
    }

    private function montarSerieEstatisticas(
        ?int $ownerId,
        string $aba,
        Carbon $dataInicio,
        Carbon $dataFim
    ): array {
        $periodo = CarbonPeriod::create($dataInicio->copy()->startOfDay(), $dataFim->copy()->startOfDay());

        $emprestimosPorDia = $this->emprestimosQuery($ownerId)
            ->select(
                DB::raw('DATE(data_contratacao) as dia'),
                DB::raw('COUNT(*) as quantidade'),
                DB::raw('COALESCE(SUM(valor_principal), 0) as volume')
            )
            ->whereBetween('data_contratacao', [$dataInicio->toDateString(), $dataFim->toDateString()])
            ->groupBy('dia')
            ->get()
            ->keyBy('dia');

        $receitaPorDia = $this->parcelasQuery($ownerId)
            ->select(
                'data_pagamento as dia',
                DB::raw('COALESCE(SUM(valor_pago), 0) as total_pago')
            )
            ->whereNotNull('data_pagamento')
            ->whereBetween('data_pagamento', [$dataInicio->toDateString(), $dataFim->toDateString()])
            ->groupBy('data_pagamento')
            ->get()
            ->keyBy('dia');

        $pontos = [];
        foreach ($periodo as $data) {
            $chave = $data->toDateString();
            $qtdEmp = (int) ($emprestimosPorDia[$chave]->quantidade ?? 0);
            $volEmp = (float) ($emprestimosPorDia[$chave]->volume ?? 0);
            $recDia = (float) ($receitaPorDia[$chave]->total_pago ?? 0);

            $valorPrincipal = match ($aba) {
                'emprestimos_realizados' => $qtdEmp,
                'receita' => round($recDia, 2),
                default => round($volEmp + $recDia, 2),
            };

            $pontos[] = [
                'data' => $chave,
                'label' => $data->format('d/m'),
                'valor' => $valorPrincipal,
                'emprestimos_quantidade' => $qtdEmp,
                'emprestimos_volume' => round($volEmp, 2),
                'receita' => round($recDia, 2),
            ];
        }

        return $pontos;
    }
}