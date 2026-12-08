<?php

namespace App\Support;

/**
 * CPF e CNPJ do tomador, do jeito que a coluna guarda e a Notaas recebe.
 *
 * O CNPJ deixou de ser só número: pela IN RFB 2.229/2024, os CNPJs emitidos
 * a partir de julho de 2026 têm letras maiúsculas nas 12 primeiras posições,
 * e só os dois dígitos verificadores continuam numéricos. A Notaas aceita o
 * formato no Ambiente Nacional, onde a HelpFlux emite (documentação conferida
 * em 08/12/2026). Até então tudo aqui tirava o que não fosse dígito, e um
 * CNPJ desses virava outro número, ou era recusado como inválido.
 */
final class Documento
{
    /** Sem máscara e em maiúsculas: "12.abc.345/01de-35" vira "12ABC34501DE35". */
    public static function limpar(?string $valor): string
    {
        return strtoupper((string) preg_replace('/[^0-9A-Za-z]/', '', (string) $valor));
    }

    public static function ehCpf(string $limpo): bool
    {
        return (bool) preg_match('/^\d{11}$/', $limpo);
    }

    public static function ehCnpj(string $limpo): bool
    {
        return (bool) preg_match('/^[0-9A-Z]{12}\d{2}$/', $limpo);
    }

    /** Com a máscara, para a tela. O que não for CPF nem CNPJ sai como está. */
    public static function formatar(string $limpo): string
    {
        return match (true) {
            self::ehCpf($limpo) => preg_replace('/^(\d{3})(\d{3})(\d{3})(\d{2})$/', '$1.$2.$3-$4', $limpo),
            self::ehCnpj($limpo) => preg_replace('/^(.{2})(.{3})(.{3})(.{4})(\d{2})$/', '$1.$2.$3/$4-$5', $limpo),
            default => $limpo,
        };
    }
}
