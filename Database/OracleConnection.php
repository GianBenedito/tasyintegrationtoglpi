<?php


namespace TasyIntegration\Database;

use RuntimeException;

class OracleConnection
{
    private $connection = null;

    private array $config;

    public function __construct()
    {
        $configPath = '/etc/ame-tasy/oracle.php';

        if (!file_exists($configPath)) {
            throw new RuntimeException(
                'Arquivo de configuração Oracle não encontrado.'
            );
        }

        $this->config = require $configPath;
    }

    public function connect()
    {
        if ($this->connection !== null) {
            return $this->connection;
        }

        $connectionString = sprintf(
            '(DESCRIPTION=
                (ADDRESS=
                    (PROTOCOL=TCP)
                    (HOST=%s)
                    (PORT=%s)
                )
                (CONNECT_DATA=
                    (SID=%s)
                )
            )',
            $this->config['host'],
            $this->config['port'],
            $this->config['sid']
        );

        $connection = @oci_connect(
            $this->config['username'],
            $this->config['password'],
            $connectionString,
            'AL32UTF8'
        );

        if (!$connection) {
            $error = oci_error();

            throw new RuntimeException(
                'Falha na conexão Oracle: ' .
                ($error['message'] ?? 'Erro desconhecido')
            );
        }

        $this->connection = $connection;

        return $this->connection;
    }

    public function close(): void
    {
        if ($this->connection !== null) {
            oci_close($this->connection);
            $this->connection = null;
        }
    }
}
