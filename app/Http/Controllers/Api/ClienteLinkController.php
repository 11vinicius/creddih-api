<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ClienteLinkController extends Controller
{
    public function gerar(Request $request)
    {
        $hours = (int) $request->input('expires_in_hours', 72);
        $expiresAt = now()->addHours(max(1, min($hours, 720)))->timestamp;

        $payload = base64_encode(json_encode([
            'uid' => $request->user()->id,
            'exp' => $expiresAt,
        ]));
        $payload = rtrim(strtr($payload, '+/', '-_'), '=');
        $sig = hash_hmac('sha256', $payload, config('app.key'));
        $token = "{$payload}.{$sig}";

        $origin = $request->headers->get('Origin');
        $refererHost = null;
        $referer = $request->headers->get('Referer');
        if ($referer) {
            $parts = parse_url($referer);
            if (!empty($parts['scheme']) && !empty($parts['host'])) {
                $refererHost = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
            }
        }

        $frontendUrl = rtrim(
            config('app.frontend_url')
                ?: env('FRONTEND_URL')
                ?: ($origin ?: $refererHost)
                ?: 'http://187.127.59.110',
            '/'
        );

        return response()->json([
            'token' => $token,
            'expires_at' => date('c', $expiresAt),
            'url' => "{$frontendUrl}/cadastro/{$token}",
        ]);
    }

    public function validar(string $token)
    {
        $data = $this->decodeToken($token);
        if (!$data) {
            return response()->json(['message' => 'Link inválido ou expirado.'], 404);
        }

        return response()->json([
            'valid' => true,
            'expires_at' => date('c', $data['exp']),
        ]);
    }

    public function cadastrarPublico(Request $request, string $token)
    {
        $data = $this->decodeToken($token);
        if (!$data) {
            return response()->json(['message' => 'Link inválido ou expirado.'], 422);
        }

        $userId = (int) $data['uid'];

        $request->merge([
            'cpf' => $this->somenteDigitos($request->input('cpf')),
            'cnpj_empresa' => $this->somenteDigitos($request->input('cnpj_empresa')),
            'cep_empresa' => $this->somenteDigitos($request->input('cep_empresa')),
            'telefone_empresa' => $this->somenteDigitos($request->input('telefone_empresa')),
            'cep' => $this->somenteDigitos($request->input('cep')),
            'estado' => $request->filled('estado') ? strtoupper(trim((string) $request->input('estado'))) : null,
            'telefone_1' => $this->somenteDigitos($request->input('telefone_1')),
            'telefone_2' => $this->somenteDigitos($request->input('telefone_2')),
            'telefone_3' => $this->somenteDigitos($request->input('telefone_3')),
            'telefone_4' => $this->somenteDigitos($request->input('telefone_4')),
            'telefone_5' => $this->somenteDigitos($request->input('telefone_5')),
        ]);

        $dados = $request->validate([
            'nome_completo' => ['required', 'string', 'max:255'],
            'tipo_documento' => ['nullable', 'string', 'max:20'],
            'cpf' => [
                'required',
                'string',
                'size:11',
                Rule::unique('clientes', 'cpf')
                    ->where(fn ($query) => $query->where('user_id', $userId)),
            ],
            'empresa_razao_social' => ['nullable', 'string', 'max:255'],
            'cnpj_empresa' => ['nullable', 'string', 'size:14'],
            'inscricao_estadual' => ['nullable', 'string', 'max:30'],
            'cep_empresa' => ['nullable', 'string', 'size:8'],
            'telefone_empresa' => ['nullable', 'string', 'max:20'],
            'email_empresa' => ['nullable', 'email', 'max:255'],
            'endereco_empresa' => ['nullable', 'string', 'max:255'],
            'convenio' => ['nullable', 'string', 'max:120'],

            'telefone_1_ddi' => ['nullable', 'string', 'max:10'],
            'telefone_1' => ['required', 'string', 'min:10', 'max:15'],
            'telefone_1_quem' => ['nullable', 'string', 'max:120'],

            'telefone_2_ddi' => ['nullable', 'string', 'max:10'],
            'telefone_2' => ['required', 'string', 'min:10', 'max:15'],
            'telefone_2_quem' => ['nullable', 'string', 'max:120'],

            'telefone_3_ddi' => ['nullable', 'string', 'max:10'],
            'telefone_3' => ['required', 'string', 'min:10', 'max:15'],
            'telefone_3_quem' => ['nullable', 'string', 'max:120'],

            'telefone_4_ddi' => ['nullable', 'string', 'max:10'],
            'telefone_4' => ['nullable', 'string', 'min:10', 'max:15'],
            'telefone_4_quem' => ['nullable', 'string', 'max:120'],

            'telefone_5_ddi' => ['nullable', 'string', 'max:10'],
            'telefone_5' => ['nullable', 'string', 'min:10', 'max:15'],
            'telefone_5_quem' => ['nullable', 'string', 'max:120'],

            'cep' => ['nullable', 'string', 'size:8'],
            'estado' => ['nullable', 'string', 'size:2'],
            'cidade' => ['nullable', 'string', 'max:120'],
            'endereco' => ['nullable', 'string', 'max:255'],

            'localizacoes' => ['required', 'array', 'min:3', 'max:5'],
            'localizacoes.0.nome' => ['required', 'string', 'max:120'],
            'localizacoes.0.link_maps' => ['required', 'url', 'max:500'],
            'localizacoes.1.nome' => ['required', 'string', 'max:120'],
            'localizacoes.1.link_maps' => ['required', 'url', 'max:500'],
            'localizacoes.2.nome' => ['required', 'string', 'max:120'],
            'localizacoes.2.link_maps' => ['required', 'url', 'max:500'],
            'localizacoes.3.nome' => ['nullable', 'string', 'max:120'],
            'localizacoes.3.link_maps' => ['nullable', 'url', 'max:500'],
            'localizacoes.4.nome' => ['nullable', 'string', 'max:120'],
            'localizacoes.4.link_maps' => ['nullable', 'url', 'max:500'],
        ], [
            'cpf.required' => 'O CPF é obrigatório.',
            'cpf.size' => 'O CPF deve conter exatamente 11 dígitos.',
            'cpf.unique' => 'Este CPF já está cadastrado para este usuário.',
            'telefone_1.required' => 'O Telefone 1 é obrigatório.',
            'telefone_2.required' => 'O Telefone 2 é obrigatório.',
            'telefone_3.required' => 'O Telefone 3 é obrigatório.',
            'localizacoes.min' => 'Informe pelo menos 3 localizações.',
        ]);

        $dados['user_id'] = $userId;
        $dados['status'] = 'ativo';
        $dados['tipo_documento'] = $dados['tipo_documento'] ?? 'CPF';

        try {
            $cliente = DB::transaction(function () use ($dados) {
                return Cliente::create($dados);
            });
        } catch (QueryException $e) {
            if ($this->isCpfDuplicado($e)) {
                $mensagem = 'Este CPF já está cadastrado para este usuário.';

                return response()->json([
                    'message' => $mensagem,
                    'errors' => [
                        'cpf' => [$mensagem],
                    ],
                ], 422);
            }

            throw $e;
        }

        return response()->json([
            'message' => 'Cadastro enviado com sucesso!',
            'id' => $cliente->id,
        ], 201);
    }

    private function somenteDigitos(mixed $valor): ?string
    {
        if ($valor === null) {
            return null;
        }

        $digitos = preg_replace('/\D+/', '', (string) $valor);

        return $digitos === '' ? null : $digitos;
    }

    private function isCpfDuplicado(QueryException $e): bool
    {
        $code = $e->errorInfo[1] ?? null;
        $sqlState = $e->errorInfo[0] ?? null;

        return in_array($code, [1062], true)
            || in_array($sqlState, ['23000', '23505'], true);
    }

    private function decodeToken(string $token): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2) return null;

        [$payload, $sig] = $parts;
        $expected = hash_hmac('sha256', $payload, config('app.key'));
        if (!hash_equals($expected, $sig)) return null;

        $json = base64_decode(strtr($payload, '-_', '+/'), true);
        if (!$json) return null;

        $data = json_decode($json, true);
        if (!is_array($data) || empty($data['uid']) || empty($data['exp'])) return null;
        if (time() > (int) $data['exp']) return null;

        return $data;
    }
}