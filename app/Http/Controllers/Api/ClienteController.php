<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class ClienteController extends Controller
{
    public function index(Request $request)
    {
        $userId = auth('api')->id();

        $clientes = Cliente::query()
            ->where('user_id', $userId)
            ->when($request->busca, function ($query, $busca) {
                $query->where(function ($q) use ($busca) {
                    $q->where('nome_completo', 'like', "%{$busca}%")
                      ->orWhere('cpf', 'like', "%{$busca}%")
                      ->orWhere('email', 'like', "%{$busca}%");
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
        $dados = $this->validar($request);
        $dados['user_id'] = auth('api')->id();

        $dados = $this->uploadDocumentos($request, $dados);

        $cliente = Cliente::create($dados);

        return response()->json([
            'message' => 'Cliente cadastrado com sucesso!',
            'data' => $cliente
        ], 201);
    }

    public function show(Cliente $cliente)
    {
        $this->autorizarCliente($cliente);

        return response()->json([
            'data' => $cliente
        ]);
    }

    public function update(Request $request, Cliente $cliente)
    {
        $this->autorizarCliente($cliente);

        $dados = $this->validar($request, $cliente->id);

        $dados = $this->uploadDocumentos(
            $request,
            $dados,
            $cliente
        );

        $cliente->update($dados);

        return response()->json([
            'message' => 'Cliente atualizado com sucesso!',
            'data' => $cliente->fresh()
        ]);
    }

    public function destroy(Cliente $cliente)
    {
        $this->autorizarCliente($cliente);

        $cliente->delete();

        return response()->json([
            'message' => 'Cliente excluído com sucesso!'
        ]);
    }

    private function autorizarCliente(Cliente $cliente): void
    {
        if ((int) $cliente->user_id !== (int) auth('api')->id()) {
            abort(403, 'Acesso negado a este cliente.');
        }
    }

    private function validar(Request $request, $id = null)
    {
        return $request->validate([
            'nome_completo' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],

            'cpf' => [
                'nullable',
                'string',
                Rule::unique('clientes', 'cpf')->ignore($id)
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
        ]);
    }

    private function uploadDocumentos(
        Request $request,
        array $dados,
        ?Cliente $cliente = null
    ) {
        $campos = [
            'selfie_cliente',
            'documento_frente',
            'documento_verso',
            'comprovante_endereco',
            'documento_adicional',
        ];

        foreach ($campos as $campo) {
            if ($request->hasFile($campo)) {

                if ($cliente && $cliente->$campo) {
                    Storage::disk('public')->delete($cliente->$campo);
                }

                $dados[$campo] = $request
                    ->file($campo)
                    ->store('clientes/documentos', 'public');
            }
        }

        return $dados;
    }
}