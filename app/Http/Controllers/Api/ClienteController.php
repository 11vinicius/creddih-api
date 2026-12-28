<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class ClienteController extends Controller
{
    private const DOCUMENTOS_CAMPOS = [
        'comprovante_residencia' => 'comprovante_residencia_path',
        'selfie' => 'selfie_path',
        'rg_frente' => 'rg_frente_path',
        'rg_verso' => 'rg_verso_path',
    ];

    public function index(Request $request)
    {
        $userId = auth('api')->id();

        $clientes = Cliente::query()
            ->where('user_id', $userId)
            ->when($request->busca, function ($query, $busca) {
                $digitos = preg_replace('/\D+/', '', (string) $busca);
                $query->where(function ($q) use ($busca, $digitos) {
                    $q->where('nome_completo', 'like', "%{$busca}%")
                        ->orWhere('empresa_razao_social', 'like', "%{$busca}%")
                        ->orWhere('email_empresa', 'like', "%{$busca}%");

                    if ($digitos !== '') {
                        $q->orWhere('cpf', 'like', "%{$digitos}%")
                            ->orWhere('cnpj_empresa', 'like', "%{$digitos}%");
                    }
                });
            })
            ->when($request->status, function ($query, $status) {
                $query->where('status', $status);
            })
            ->latest()
            ->paginate($request->get('per_page', 15));

        return response()->json($clientes);
    }

    public function store(Request $request)
    {
        $userId = (int) auth('api')->id();
        $dados = $this->validar($request, null, $userId);
        $dados['user_id'] = $userId;
        $dados['status'] = $dados['status'] ?? 'ativo';

        $pathsCriados = [];

        foreach (self::DOCUMENTOS_CAMPOS as $inputKey => $colunaPath) {
            if ($request->hasFile($inputKey)) {
                $path = $this->salvarDocumento($request->file($inputKey), $userId, $dados['cpf'], $inputKey);
                $dados[$colunaPath] = $path;
                $pathsCriados[] = $path;
            }
        }

        try {
            $cliente = Cliente::create($dados);
        } catch (QueryException $e) {
            Storage::disk('public')->delete($pathsCriados);

            if ($this->isCpfDuplicado($e)) {
                return $this->respostaCpfDuplicado();
            }

            throw $e;
        }

        return response()->json([
            'message' => 'Cliente cadastrado com sucesso!',
            'data' => $cliente,
        ], 201);
    }

    public function show(Cliente $cliente)
    {
        $this->autorizarCliente($cliente);

        return response()->json([
            'data' => $cliente,
        ]);
    }

    public function update(Request $request, Cliente $cliente)
    {
        $this->autorizarCliente($cliente);

        $userId = (int) $cliente->user_id;
        $dados = $this->validar($request, $cliente->id, $userId);

        $pathsAntigosParaApagar = [];
        $pathsNovos = [];

        foreach (self::DOCUMENTOS_CAMPOS as $inputKey => $colunaPath) {
            if ($request->hasFile($inputKey)) {
                $novoPath = $this->salvarDocumento($request->file($inputKey), $userId, $dados['cpf'], $inputKey);
                $dados[$colunaPath] = $novoPath;
                $pathsNovos[] = $novoPath;

                if ($cliente->{$colunaPath}) {
                    $pathsAntigosParaApagar[] = $cliente->{$colunaPath};
                }
            }
        }

        try {
            $cliente->update($dados);
        } catch (QueryException $e) {
            Storage::disk('public')->delete($pathsNovos);

            if ($this->isCpfDuplicado($e)) {
                return $this->respostaCpfDuplicado();
            }

            throw $e;
        }

        if ($pathsAntigosParaApagar !== []) {
            Storage::disk('public')->delete($pathsAntigosParaApagar);
        }

        return response()->json([
            'message' => 'Cliente atualizado com sucesso!',
            'data' => $cliente->fresh(),
        ]);
    }

    public function destroy(Cliente $cliente)
    {
        $this->autorizarCliente($cliente);

        $cliente->delete();

        return response()->json([
            'message' => 'Cliente excluído com sucesso!',
        ]);
    }

    private function salvarDocumento(UploadedFile $arquivo, int $userId, string $cpf, string $tipo): string
    {
        $pasta = "clientes/{$userId}/{$cpf}/{$tipo}";

        return $arquivo->store($pasta, 'public');
    }

    private function autorizarCliente(Cliente $cliente): void
    {
        if ((int) $cliente->user_id !== (int) auth('api')->id()) {
            abort(403, 'Acesso negado a este cliente.');
        }
    }

    private function validar(Request $request, $id = null, ?int $userId = null): array
    {
        $userId = $userId ?? (int) auth('api')->id();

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

        return $request->validate([
            'status' => ['nullable', 'string', 'max:40'],

            // Dados Pessoais
            'nome_completo' => ['required', 'string', 'max:255'],
            'tipo_documento' => ['nullable', 'string', 'max:20'],
            'cpf' => [
                'required',
                'string',
                'size:11',
                Rule::unique('clientes', 'cpf')
                    ->where(fn ($query) => $query->where('user_id', $userId))
                    ->ignore($id),
            ],
            'empresa_razao_social' => ['nullable', 'string', 'max:255'],
            'cnpj_empresa' => ['nullable', 'string', 'size:14'],
            'inscricao_estadual' => ['nullable', 'string', 'max:30'],
            'cep_empresa' => ['nullable', 'string', 'size:8'],
            'telefone_empresa' => ['nullable', 'string', 'max:20'],
            'email_empresa' => ['nullable', 'email', 'max:255'],
            'endereco_empresa' => ['nullable', 'string', 'max:255'],
            'convenio' => ['nullable', 'string', 'max:120'],

            // Contatos (3 obrigatórios, até 5)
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

            // Endereço
            'cep' => ['nullable', 'string', 'size:8'],
            'estado' => ['nullable', 'string', 'size:2'],
            'cidade' => ['nullable', 'string', 'max:120'],
            'endereco' => ['nullable', 'string', 'max:255'],

            // Localizações (3 obrigatórias, até 5)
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

            // Documentos / Imagens
            'comprovante_residencia' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:5120'],
            'selfie' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:5120'],
            'rg_frente' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:5120'],
            'rg_verso' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:5120'],
        ], [
            'cpf.required' => 'O CPF é obrigatório.',
            'cpf.size' => 'O CPF deve conter exatamente 11 dígitos.',
            'cpf.unique' => 'Este CPF já está cadastrado para este usuário.',
            'telefone_1.required' => 'O Telefone 1 é obrigatório.',
            'telefone_2.required' => 'O Telefone 2 é obrigatório.',
            'telefone_3.required' => 'O Telefone 3 é obrigatório.',
            'localizacoes.min' => 'Informe pelo menos 3 localizações.',
            'comprovante_residencia.image' => 'O comprovante de residência deve ser uma imagem.',
            'selfie.image' => 'A selfie deve ser uma imagem.',
            'rg_frente.image' => 'A foto da frente do RG deve ser uma imagem.',
            'rg_verso.image' => 'A foto do verso do RG deve ser uma imagem.',
        ]);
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

    private function respostaCpfDuplicado()
    {
        $mensagem = 'Este CPF já está cadastrado para este usuário.';

        return response()->json([
            'message' => $mensagem,
            'errors' => [
                'cpf' => [$mensagem],
            ],
        ], 422);
    }
}