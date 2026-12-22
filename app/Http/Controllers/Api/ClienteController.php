<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class ClienteController extends Controller
{
    private const CAMPOS_DOCUMENTOS = [
        'selfie_cliente',
        'documento_frente',
        'documento_verso',
        'comprovante_endereco',
        'documento_adicional',
    ];

    public function index(Request $request)
    {
        $userId = auth('api')->id();

        $clientes = Cliente::query()
            ->where('user_id', $userId)
            ->when($request->busca, function ($query, $busca) {$query->where(function ($q) use ($busca) {
                    $q->where('nome_completo', 'like', "\%{$busca}%")
                      ->orWhere('cpf', 'like', "%{$busca}%")
                      ->orWhere('email', 'like', "%{$busca}%");
                });
            })
            ->when($request->status, function ($query,$status) {
                $query->where('status',$status);
            })
            ->latest()
            ->paginate($request->get('per_page', 15));

        return response()->json($clientes);
    }

    public function store(Request $request)
    {
        $userId = (int) auth('api')->id();
        $dados =$this->validar($request, null,$userId);
        $dados['user_id'] =$userId;

        $dados =$this->uploadDocumentos($request,$dados);

        try {
            $cliente = Cliente::create($dados);
        } catch (QueryException $e) {$this->removerDocumentosEnviados($request,$dados);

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

    public function update(Request $request, Cliente$cliente)
    {
        $this->autorizarCliente($cliente);

        $userId = (int)$cliente->user_id;
        $dados = $this->validar($request, $cliente->id,$userId);

        $dados = $this->uploadDocumentos($request,
            $dados,$cliente
        );

        try {
            $cliente->update($dados);
        } catch (QueryException $e) {$this->removerDocumentosEnviados($request,$dados);

            if ($this->isCpfDuplicado($e)) {
                return $this->respostaCpfDuplicado();
            }

            throw $e;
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

    private function autorizarCliente(Cliente $cliente): void
    {
        if ((int) $cliente->user_id !== (int) auth('api')->id()) {
            abort(403, 'Acesso negado a este cliente.');
        }
    }

    private function validar(Request $request, $id = null, ?int $userId = null)
    {
        $userId =$userId ?? (int) auth('api')->id();

        if ($request->exists('cpf')) {$cpfLimpo = $this->normalizarCpf($request->input('cpf'));
            $request->merge(['cpf' =>$cpfLimpo]);
        }

        return $request->validate([
            'nome_completo' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],

            'cpf' => [
                'nullable',
                'string',
                'size:11',
                Rule::unique('clientes', 'cpf')
                    ->where(fn ($query) => $query->where('user_id',$userId))
                    ->ignore($id),
            ],

            'rg' => ['nullable', 'string', 'max:20'],
            'data_emissao_rg' => ['nullable', 'date'],
            'orgao_expedidor' => ['nullable', 'string'],

            'sexo' => ['nullable', 'string'],
            'estado_civil' => ['nullable', 'string'],
            'data_nascimento' => ['nullable', 'date'],

            'telefone_1' => ['nullable', 'string'],
            'telefone_2' => ['nullable', 'string'],
            'telefone_3' => ['nullable', 'string'],

            'cep' => ['nullable', 'string'],
            'endereco' => ['nullable', 'string'],
            'cidade' => ['nullable', 'string'],
            'estado' => ['nullable', 'string', 'size:2'],

            'nome_pai' => ['nullable', 'string'],
            'telefone_pai' => ['nullable', 'string'],

            'nome_mae' => ['nullable', 'string'],
            'telefone_mae' => ['nullable', 'string'],

            'nome_conjuge' => ['nullable', 'string'],
            'telefone_conjuge' => ['nullable', 'string'],

            'endereco_residencial' => ['nullable', 'string'],

            'nome_referencia_1' => ['nullable', 'string'],
            'telefone_referencia_1' => ['nullable', 'string'],

            'nome_referencia_2' => ['nullable', 'string'],
            'telefone_referencia_2' => ['nullable', 'string'],

            'status' => ['nullable', 'string'],

            // Documentação
            'selfie_cliente' => ['nullable', 'image', 'max:5120'],
            'documento_frente' => ['nullable', 'file', 'max:5120'],
            'documento_verso' => ['nullable', 'file', 'max:5120'],
            'comprovante_endereco' => ['nullable', 'file', 'max:5120'],
            'documento_adicional' => ['nullable', 'file', 'max:5120'],

            // Dados profissionais
            'profissao' => ['nullable', 'string'],
            'renda_mensal' => ['nullable', 'numeric', 'min:0'],
            'renda_extra' => ['nullable', 'numeric', 'min:0'],

            'tipo_fonte_pagadora' => ['nullable', 'string'],
            'nome_empregador' => ['nullable', 'string'],
            'cnpj_empregador' => ['nullable', 'string'],

            'tempo_servico' => ['nullable', 'string'],

            'endereco_empregador' => ['nullable', 'string'],
            'cidade_empregador' => ['nullable', 'string'],
            'estado_empregador' => ['nullable', 'string', 'size:2'],

            'observacoes_gerais' => ['nullable', 'string'],
        ], [
            'cpf.size' => 'O CPF deve conter exatamente 11 dígitos.',
            'cpf.unique' => 'Este CPF já está cadastrado para este usuário.',
        ]);
    }

    private function normalizarCpf(mixed $cpf): ?string
    {
        if ($cpf === null) {
            return null;
        }

        $digitos = preg_replace('/\D+/', '', (string)$cpf);

        return $digitos === '' ? null : $digitos;
    }

    private function isCpfDuplicado(QueryException $e): bool
    {
        $code =$e->errorInfo[1] ?? null;
        $sqlState =$e->errorInfo[0] ?? null;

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

    private function removerDocumentosEnviados(Request $request, array$dados): void
    {
        foreach (self::CAMPOS_DOCUMENTOS as $campo) {
            if ($request->hasFile($campo) && !empty($dados[$campo])) {
                Storage::disk('public')->delete($dados[$campo]);
            }
        }
    }

    private function uploadDocumentos(
        Request $request,
        array $dados,
        ?Cliente $cliente = null
    ) {
        foreach (self::CAMPOS_DOCUMENTOS as $campo) {
            if ($request->hasFile($campo)) {
                if ($cliente && $cliente->$campo) {
                    Storage::disk('public')->delete($cliente->$campo);
                }

                $dados[$campo] =$request
                    ->file($campo)
                    ->store('clientes/documentos', 'public');
            }
        }

        return $dados;
    }
}