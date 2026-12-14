<?php


namespace TasyIntegration\Repositories;

use TasyIntegration\Database\OracleConnection;
use RuntimeException;

class OrdemServicoRepository
{
    private $connection;

    public function __construct(OracleConnection $database)
    {
        $this->connection = $database->connect();
    }

    /**
     * Localiza tabelas e views relacionadas a ordens de serviço.
     */
    public function listarObjetosOrdemServico(): array
    {
        $sql = "
            SELECT
                OBJECT_NAME,
                OBJECT_TYPE
            FROM ALL_OBJECTS
            WHERE OWNER = USER
              AND OBJECT_TYPE IN ('TABLE', 'VIEW')
              AND UPPER(OBJECT_NAME) LIKE '%ORDEM%SERVICO%'
            ORDER BY OBJECT_TYPE, OBJECT_NAME
        ";

        $stmt = oci_parse($this->connection, $sql);

        if (!oci_execute($stmt)) {
            $erro = oci_error($stmt);
            throw new RuntimeException($erro['message']);
        }

        $resultado = [];

        while ($linha = oci_fetch_assoc($stmt)) {
            $resultado[] = $linha;
        }

        oci_free_statement($stmt);

        return $resultado;
    }

    /**
     * Consulta as colunas de uma tabela ou view.
     */
    public function listarColunas(string $objeto): array
    {
        if (!preg_match('/^[A-Z0-9_$#]+$/i', $objeto)) {
            throw new RuntimeException('Nome de objeto inválido.');
        }

        $sql = "
            SELECT
                COLUMN_NAME,
                DATA_TYPE,
                NULLABLE,
                DATA_LENGTH
            FROM USER_TAB_COLUMNS
            WHERE TABLE_NAME = UPPER(:objeto)
            ORDER BY COLUMN_ID
        ";

        $stmt = oci_parse($this->connection, $sql);

        oci_bind_by_name($stmt, ':objeto', $objeto);

        if (!oci_execute($stmt)) {
            $erro = oci_error($stmt);
            throw new RuntimeException($erro['message']);
        }

        $resultado = [];

        while ($linha = oci_fetch_assoc($stmt)) {
            $resultado[] = $linha;
        }

        oci_free_statement($stmt);

        return $resultado;
    }
}
