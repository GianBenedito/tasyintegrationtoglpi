<?php
namespace TasyIntegration\Services;

use TasyIntegration\Database\OracleConnection;
use DateTime;
use RuntimeException;
use Throwable;

class TasyService
{
    private $connection;

    /**
     * Parâmetros de referência da OS 980829.
     */
    private const OS_REFERENCIA = [
        'equipamento'        => 240513,
        'classificacao'      => 'S',
        'tipo_ordem'         => '1',
        'grupo_planejamento' => 306,
        'grupo_trabalho'     => 768,
        'prioridade'         => 'M',
        'status'             => '1',
        'origem'             => '4',
        'contato'            => 'VIA RAMAL',
    ];

    /**
     * Estabelece conexão com o banco Oracle do Tasy.
     */
    public function __construct()
    {
        $database = new OracleConnection();
        $this->connection = $database->connect();

        if (!$this->connection) {
            throw new RuntimeException(
                'Não foi possível estabelecer conexão com o Tasy.'
            );
        }
    }

    /**
     * Encerra a conexão Oracle.
     */
    public function fecharConexao(): void
    {
        if ($this->connection) {
            oci_close($this->connection);
            $this->connection = null;
        }
    }

    /**
     * Libera a conexão quando o objeto é destruído.
     */
    public function __destruct()
    {
        $this->fecharConexao();
    }

    /**
     * Retorna a conexão Oracle.
     */
    private function getConnection()
    {
        if (!$this->connection) {
            throw new RuntimeException(
                'A conexão com o Tasy não está disponível.'
            );
        }

        return $this->connection;
    }

    /**
     * Obtém a mensagem de erro do Oracle.
     */
    private function obterErroOracle($recurso): string
    {
        $erro = oci_error($recurso);

        if (!$erro) {
            return 'Erro Oracle não identificado.';
        }

        return trim($erro['message'] ?? 'Erro Oracle não identificado.');
    }

    /**
     * Testa a comunicação com o banco Tasy.
     */
    public function testarConexao(): bool
    {
        $connection = $this->getConnection();

        $sql = "
            SELECT SYSDATE AS DATA_BANCO
            FROM DUAL
        ";

        $stmt = oci_parse($connection, $sql);

        if (!$stmt) {
            throw new RuntimeException(
                'Erro ao preparar consulta: ' .
                $this->obterErroOracle($connection)
            );
        }

        try {
            if (!oci_execute($stmt)) {
                throw new RuntimeException(
                    'Erro ao consultar o Tasy: ' .
                    $this->obterErroOracle($stmt)
                );
            }

            $resultado = oci_fetch_assoc($stmt);

            return !empty($resultado['DATA_BANCO']);

        } finally {
            oci_free_statement($stmt);
        }
    }

    /**
     * Localiza uma pessoa física no Tasy utilizando os dados
     * cadastrados no usuário do GLPI.
     *
     * Critérios:
     * - Nome completo;
     * - Data de nascimento em glpi_users.comment;
     * - Correspondência única no Tasy.
     */
    public function localizarPessoaPorUsuarioGlpi(int $usersId): array
    {
        if (!class_exists('\User')) {
            throw new RuntimeException(
                'Classe User do GLPI não está carregada.'
            );
        }

        $usuario = new \User();

        if (!$usuario->getFromDB($usersId)) {
            throw new RuntimeException(
                'Usuário GLPI não encontrado: ' . $usersId
            );
        }

        $dadosUsuario = $usuario->fields;

        $nome = trim(
            ($dadosUsuario['firstname'] ?? '') . ' ' .
            ($dadosUsuario['realname'] ?? '')
        );

        $nome = preg_replace('/\s+/', ' ', $nome);

        if ($nome === '') {
            throw new RuntimeException(
                'Nome completo não encontrado no cadastro GLPI.'
            );
        }

        $dataNascimento = trim(
            (string) ($dadosUsuario['comment'] ?? '')
        );

        $data = DateTime::createFromFormat(
            '!d-m-Y',
            $dataNascimento
        );

        $errosData = DateTime::getLastErrors();

        if (
            !$data ||
            (
                $errosData !== false &&
                (
                    $errosData['warning_count'] > 0 ||
                    $errosData['error_count'] > 0
                )
            ) ||
            $data->format('d-m-Y') !== $dataNascimento
        ) {
            throw new RuntimeException(
                'Data de nascimento inválida no cadastro GLPI. ' .
                'Formato esperado: DD-MM-AAAA.'
            );
        }

        $connection = $this->getConnection();

        $sql = "
            SELECT
                CD_PESSOA_FISICA,
                NM_PESSOA_FISICA,
                TO_CHAR(
                    DT_NASCIMENTO,
                    'DD-MM-YYYY'
                ) AS DATA_NASCIMENTO,
                CD_FUNCIONARIO,
                IE_FUNCIONARIO
            FROM TASY.PESSOA_FISICA
            WHERE NLSSORT(
                      UPPER(REGEXP_REPLACE(TRIM(NM_PESSOA_FISICA), '[[:space:]]+', ' ')),
                      'NLS_SORT=BINARY_AI'
                  ) = NLSSORT(
                      UPPER(REGEXP_REPLACE(TRIM(:nome), '[[:space:]]+', ' ')),
                      'NLS_SORT=BINARY_AI'
                  )
              AND TRUNC(DT_NASCIMENTO) =
                  TO_DATE(:data_nascimento, 'DD-MM-YYYY')
        ";

        $stmt = oci_parse($connection, $sql);

        if (!$stmt) {
            throw new RuntimeException(
                'Erro ao preparar consulta de pessoa: ' .
                $this->obterErroOracle($connection)
            );
        }

        try {
            oci_bind_by_name($stmt, ':nome', $nome, 255);

            oci_bind_by_name(
                $stmt,
                ':data_nascimento',
                $dataNascimento,
                10
            );

            if (!oci_execute($stmt)) {
                throw new RuntimeException(
                    'Erro ao pesquisar pessoa no Tasy: ' .
                    $this->obterErroOracle($stmt)
                );
            }

            $resultados = [];

            while ($registro = oci_fetch_assoc($stmt)) {
                $resultados[] = $registro;

                if (count($resultados) > 1) {
                    break;
                }
            }

        } finally {
            oci_free_statement($stmt);
        }

        if (count($resultados) === 0) {
            throw new RuntimeException(
                'Nenhuma pessoa correspondente encontrada no Tasy.'
            );
        }

        if (count($resultados) > 1) {
            throw new RuntimeException(
                'Mais de uma pessoa encontrada no Tasy. ' .
                'É necessária uma associação manual.'
            );
        }

        return $resultados[0];
    }

    /**
     * Localiza o login Tasy do usuário que abriu o chamado no GLPI.
     * Não exige IE_FUNCIONARIO, mas exige usuário Tasy ativo no estabelecimento 137.
     */
    public function localizarUsuarioTasyPorUsuarioGlpi(int $usersId): array
    {
        if (!class_exists('\User')) {
            throw new RuntimeException('Classe User do GLPI não está carregada.');
        }

        $usuario = new \User();
        if (!$usuario->getFromDB($usersId)) {
            throw new RuntimeException('Usuário GLPI não encontrado: ' . $usersId);
        }

        $dados = $usuario->fields;
        $nome = trim(($dados['firstname'] ?? '') . ' ' . ($dados['realname'] ?? ''));
        $nome = preg_replace('/\\s+/', ' ', $nome);
        $nascimento = trim((string) ($dados['comment'] ?? ''));
        $data = DateTime::createFromFormat('!d-m-Y', $nascimento);
        $erros = DateTime::getLastErrors();

        if ($nome === '' || !$data || ($erros !== false && ($erros['warning_count'] > 0 || $erros['error_count'] > 0)) || $data->format('d-m-Y') !== $nascimento) {
            throw new RuntimeException('Nome ou data de nascimento inválidos no cadastro do usuário GLPI #' . $usersId . '.');
        }

        $connection = $this->getConnection();
        $sql = "
            SELECT
                pf.CD_PESSOA_FISICA,
                pf.NM_PESSOA_FISICA,
                u.NM_USUARIO AS LOGIN_TASY,
                u.CD_ESTABELECIMENTO,
                u.IE_SITUACAO
            FROM TASY.PESSOA_FISICA pf
            INNER JOIN TASY.USUARIO u
                ON u.CD_PESSOA_FISICA = pf.CD_PESSOA_FISICA
            WHERE NLSSORT(UPPER(TRIM(pf.NM_PESSOA_FISICA)), 'NLS_SORT=BINARY_AI') =
                  NLSSORT(UPPER(:nome), 'NLS_SORT=BINARY_AI')
              AND TRUNC(pf.DT_NASCIMENTO) = TO_DATE(:nascimento, 'DD-MM-YYYY')
              AND u.CD_ESTABELECIMENTO = 137
              AND u.IE_SITUACAO = 'A'
        ";
        $stmt = oci_parse($connection, $sql);
        if (!$stmt) {
            throw new RuntimeException('Erro ao preparar consulta do usuário no Tasy: ' . $this->obterErroOracle($connection));
        }

        try {
            oci_bind_by_name($stmt, ':nome', $nome, 255);
            oci_bind_by_name($stmt, ':nascimento', $nascimento, 10);
            if (!oci_execute($stmt)) {
                throw new RuntimeException('Erro ao pesquisar usuário no Tasy: ' . $this->obterErroOracle($stmt));
            }
            $resultados = [];
            while ($row = oci_fetch_assoc($stmt)) {
                $resultados[] = $row;
                if (count($resultados) > 1) break;
            }
        } finally {
            oci_free_statement($stmt);
        }

        if (count($resultados) === 0) {
            throw new RuntimeException('Usuário GLPI #' . $usersId . ' não possui usuário Tasy ativo no estabelecimento 137.');
        }
        if (count($resultados) > 1) {
            throw new RuntimeException('Mais de um login Tasy ativo encontrado para o usuário GLPI #' . $usersId . '.');
        }
        return $resultados[0];
    }

    /**
     * Localiza o técnico responsável do GLPI no Tasy.
     *
     * Exige correspondência única por nome e data de nascimento,
     * vínculo de funcionário e usuário Tasy ativo no estabelecimento 137.
     *
     * @return array Dados da pessoa física e login Tasy.
     */
    public function localizarTecnicoPorUsuarioGlpi(int $usersId): array
    {
        if (!class_exists('\User')) {
            throw new RuntimeException(
                'Classe User do GLPI não está carregada.'
            );
        }

        $usuario = new \User();

        if (!$usuario->getFromDB($usersId)) {
            throw new RuntimeException(
                'Técnico GLPI não encontrado: ' . $usersId
            );
        }

        $dadosUsuario = $usuario->fields;
        $nome = trim(
            ($dadosUsuario['firstname'] ?? '') . ' ' .
            ($dadosUsuario['realname'] ?? '')
        );
        $nome = preg_replace('/\\s+/', ' ', $nome);

        if ($nome === '') {
            throw new RuntimeException(
                'Nome completo do técnico não encontrado no cadastro GLPI.'
            );
        }

        // A data de nascimento é mantida no campo Observação (comment) do GLPI.
        $dataNascimento = trim(
            (string) ($dadosUsuario['comment'] ?? '')
        );
        $data = DateTime::createFromFormat('!d-m-Y', $dataNascimento);
        $errosData = DateTime::getLastErrors();

        if (
            !$data ||
            (
                $errosData !== false &&
                (
                    $errosData['warning_count'] > 0 ||
                    $errosData['error_count'] > 0
                )
            ) ||
            $data->format('d-m-Y') !== $dataNascimento
        ) {
            throw new RuntimeException(
                'Data de nascimento inválida na Observação do usuário GLPI #' .
                $usersId . '. Formato esperado: DD-MM-AAAA.'
            );
        }

        $connection = $this->getConnection();

        // Esta consulta reproduz os critérios da relação de funcionários
        // validada para o estabelecimento 137:
        // funcionário = S, usuário ativo = A e estabelecimento = 137.
        // NLSSORT BINARY_AI ignora diferenças de caixa e acentuação no nome.
        $sql = "
            SELECT
                pf.CD_PESSOA_FISICA,
                pf.NM_PESSOA_FISICA,
                TO_CHAR(pf.DT_NASCIMENTO, 'DD-MM-YYYY') AS DATA_NASCIMENTO,
                pf.IE_FUNCIONARIO,
                u.NM_USUARIO AS LOGIN_TASY,
                u.CD_ESTABELECIMENTO,
                u.IE_SITUACAO
            FROM TASY.PESSOA_FISICA pf
            INNER JOIN TASY.USUARIO u
                ON u.CD_PESSOA_FISICA = pf.CD_PESSOA_FISICA
            WHERE NLSSORT(UPPER(TRIM(pf.NM_PESSOA_FISICA)), 'NLS_SORT=BINARY_AI') =
                  NLSSORT(UPPER(:nome), 'NLS_SORT=BINARY_AI')
              AND TRUNC(pf.DT_NASCIMENTO) =
                  TO_DATE(:data_nascimento, 'DD-MM-YYYY')
              AND pf.IE_FUNCIONARIO = 'S'
              AND u.CD_ESTABELECIMENTO = 137
              AND u.IE_SITUACAO = 'A'
            ORDER BY u.NM_USUARIO
        ";

        $stmt = oci_parse($connection, $sql);
        if (!$stmt) {
            throw new RuntimeException(
                'Erro ao preparar consulta do técnico no Tasy: ' .
                $this->obterErroOracle($connection)
            );
        }

        $resultados = [];
        try {
            oci_bind_by_name($stmt, ':nome', $nome, 255);
            oci_bind_by_name($stmt, ':data_nascimento', $dataNascimento, 10);

            if (!oci_execute($stmt)) {
                throw new RuntimeException(
                    'Erro ao pesquisar técnico no Tasy: ' .
                    $this->obterErroOracle($stmt)
                );
            }

            while ($registro = oci_fetch_assoc($stmt)) {
                // Evita contar duas vezes uma mesma associação pessoa/login.
                $chave =
                    (string) ($registro['CD_PESSOA_FISICA'] ?? '') . '|' .
                    strtoupper(trim((string) ($registro['LOGIN_TASY'] ?? '')));
                $resultados[$chave] = $registro;
            }
        } finally {
            oci_free_statement($stmt);
        }

        $resultados = array_values($resultados);

        if (count($resultados) === 0) {
            throw new RuntimeException(
                'Técnico GLPI #' . $usersId . ' não encontrado na relação de funcionários ' .
                'com usuário Tasy ativo no estabelecimento 137. Confira nome e nascimento.'
            );
        }

        // Um mesmo funcionário pode ter mais de um login ativo no Tasy.
        // Não escolhemos um login arbitrariamente: a associação exige revisão manual.
        if (count($resultados) > 1) {
            $logins = array_map(
                static function (array $registro): string {
                    return trim((string) ($registro['LOGIN_TASY'] ?? ''));
                },
                $resultados
            );

            throw new RuntimeException(
                'Foram encontrados vários logins Tasy ativos para o técnico GLPI #' .
                $usersId . ': ' . implode(', ', $logins) .
                '. É necessária uma associação manual para escolher o login correto.'
            );
        }

        return $resultados[0];
    }

    /**
     * Cria uma ordem de serviço no Tasy.
     *
     * Utiliza a procedure TASY.COM_MAN_GERAR_ORDEM_SERVICO.
     * Essa rotina grava NR_SEQ_CLIENTE como NULL internamente e retorna
     * o número da OS em NR_ORDEM_SERVICO_P.
     *
     * A procedure executa COMMIT internamente e insere uma linha-placeholder
     * de executor com logins fixos. Ao atribuir um técnico, essa linha é
     * convertida para o usuário de abertura e o técnico reais.
     *
     * @return int Número da OS criada.
     */
    public function criarOrdemServico(array $dados): int
    {
        $connection = $this->getConnection();

        $solicitante = trim(
            (string) ($dados['solicitante'] ?? '')
        );

        $descricaoBreve = trim(
            (string) ($dados['descricao_breve'] ?? '')
        );

        $descricao = trim(
            (string) ($dados['descricao'] ?? '')
        );
        $usuarioAbertura = trim((string) ($dados['usuario_abertura'] ?? ''));

        if ($usuarioAbertura === '') {
            throw new RuntimeException('Login Tasy do usuário que abriu o chamado não informado.');
        }
        if (strlen($usuarioAbertura) > 15) {
            throw new RuntimeException('Login Tasy do usuário que abriu o chamado excede 15 caracteres.');
        }

        if ($solicitante === '') {
            throw new RuntimeException(
                'Código do solicitante não informado.'
            );
        }

        if ($descricaoBreve === '') {
            throw new RuntimeException(
                'Descrição breve da OS não informada.'
            );
        }

        if (strlen($descricaoBreve) > 80) {
            throw new RuntimeException(
                'A descrição breve excede o limite de 80 caracteres da procedure.'
            );
        }

        if (strlen($descricao) > 3900) {
            throw new RuntimeException(
                'A descrição da OS excede o limite seguro de 3900 caracteres.'
            );
        }

        $sql = "
            BEGIN
                TASY.COM_MAN_GERAR_ORDEM_SERVICO(
                    NR_SEQ_LOCALIZACAO_P   => :localizacao,
                    NR_SEQ_EQUIPAMENTO_P   => :equipamento,
                    CD_PESSOA_SOLICITANTE_P => :solicitante,
                    DT_ORDEM_SERVICO_P     => :data_ordem,
                    IE_PRIORIDADE_P        => :prioridade,
                    IE_PARADO_P            => :parado,
                    DS_DANO_BREVE_P        => :descricao_breve,
                    NM_USUARIO_P           => :usuario,
                    DS_DANO_P              => :descricao,
                    IE_TIPO_ORDEM_P        => :tipo_ordem,
                    IE_STATUS_ORDEM_P      => :status,
                    IE_CLASSIFICACAO_P     => :classificacao,
                    NR_SEQ_ESTAGIO_P       => :etapa,
                    NR_GRUPO_PLANEJ_P      => :grupo_planejamento,
                    NR_GRUPO_TRABALHO_P    => :grupo_trabalho,
                    NR_SEQ_CLIENTE_P       => :cliente,
                    NR_ORDEM_SERVICO_P     => :numero_os
                );
            END;
        ";

        $stmt = oci_parse($connection, $sql);

        if (!$stmt) {
            throw new RuntimeException(
                'Erro ao preparar procedure de criação da OS: ' .
                $this->obterErroOracle($connection)
            );
        }

        // A localização é dinâmica e vem do mapeamento GLPI -> Tasy.
        // Os demais parâmetros operacionais permanecem conforme a OS de referência.
        $localizacao = (int) ($dados['localizacao'] ?? 0);
        if ($localizacao <= 0) {
            throw new RuntimeException(
                'Localização do Tasy não informada ou inválida para criação da OS.'
            );
        }

        $equipamento = self::OS_REFERENCIA['equipamento'];
        $prioridade = self::OS_REFERENCIA['prioridade'];
        $parado = 'N';
        $usuario = $usuarioAbertura;
        $tipoOrdem = self::OS_REFERENCIA['tipo_ordem'];
        $status = self::OS_REFERENCIA['status'];
        $classificacao = self::OS_REFERENCIA['classificacao'];

        // A rotina preenche a data com SYSDATE quando recebe NULL.
        $dataOrdem = null;

        // Teste controlado: informa explicitamente o estágio 231,
        // em vez de deixar a trigger definir o estágio durante o INSERT.
        $etapa = 231;
        $grupoPlanejamento = self::OS_REFERENCIA['grupo_planejamento'];
        $grupoTrabalho = self::OS_REFERENCIA['grupo_trabalho'];
        $cliente = null;

        // A procedure retorna o número como VARCHAR2.
        $numeroOs = null;

        try {
            oci_bind_by_name($stmt, ':localizacao', $localizacao, -1, \SQLT_INT);
            oci_bind_by_name($stmt, ':equipamento', $equipamento, -1, \SQLT_INT);
            oci_bind_by_name($stmt, ':solicitante', $solicitante, 30);
            oci_bind_by_name($stmt, ':data_ordem', $dataOrdem, -1, \SQLT_CHR);
            oci_bind_by_name($stmt, ':prioridade', $prioridade, 10);
            oci_bind_by_name($stmt, ':parado', $parado, 1);
            oci_bind_by_name($stmt, ':descricao_breve', $descricaoBreve, 80);
            oci_bind_by_name($stmt, ':usuario', $usuario, 15);
            oci_bind_by_name($stmt, ':descricao', $descricao, 4000);
            oci_bind_by_name($stmt, ':tipo_ordem', $tipoOrdem, 10);
            oci_bind_by_name($stmt, ':status', $status, 10);
            oci_bind_by_name($stmt, ':classificacao', $classificacao, 10);
            oci_bind_by_name($stmt, ':etapa', $etapa, -1, \SQLT_INT);
            oci_bind_by_name($stmt, ':grupo_planejamento', $grupoPlanejamento, -1, \SQLT_INT);
            oci_bind_by_name($stmt, ':grupo_trabalho', $grupoTrabalho, -1, \SQLT_INT);
            oci_bind_by_name($stmt, ':cliente', $cliente, -1, \SQLT_INT);
            oci_bind_by_name($stmt, ':numero_os', $numeroOs, 30, \SQLT_CHR);

            // A procedure contém COMMIT próprio. Não há commit adicional aqui.
            if (!oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
                throw new RuntimeException(
                    'Falha ao executar COM_MAN_GERAR_ORDEM_SERVICO: ' .
                    $this->obterErroOracle($stmt)
                );
            }

            $numeroOs = trim((string) $numeroOs);

            if ($numeroOs === '' || !ctype_digit($numeroOs)) {
                throw new RuntimeException(
                    'A procedure executou, mas não retornou um número de OS válido.'
                );
            }

            $numeroOsInt = (int) $numeroOs;

            // A procedure confirma a criação internamente. Não alteramos
            // MAN_ORDEM_SERVICO_EXEC aqui: NM_USUARIO_EXEC é NOT NULL e
            // a seleção do executor deve seguir a rotina nativa do Tasy.
            // Confirma que a OS foi criada e está acessível.
            $this->verificarOrdemServico($numeroOsInt);

            return $numeroOsInt;

        } catch (Throwable $e) {
            // A procedure faz COMMIT internamente. Este rollback só pode
            // desfazer eventual transação posterior ainda não confirmada.
            oci_rollback($connection);
            throw $e;

        } finally {
            oci_free_statement($stmt);
        }
    }

    /**
     * Substitui o executor fixo inserido pela COM_MAN_GERAR_ORDEM_SERVICO
     * pelo usuário que realmente abriu o chamado e pelo técnico atribuído.
     * A procedure de criação atualmente insere jjmskraft/jmskraft; este método
     * localiza exclusivamente essa linha da OS e a converte para os logins reais.
     */
    public function atualizarExecutorOrdemServico(int $numeroOs, string $loginAbertura, string $loginTecnico): array
    {
        $loginAbertura = trim($loginAbertura);
        $loginTecnico = trim($loginTecnico);
        if ($loginAbertura === '' || $loginTecnico === '') {
            throw new RuntimeException('Login de abertura e login do técnico são obrigatórios para atualizar o executor.');
        }
        if (strlen($loginAbertura) > 15 || strlen($loginTecnico) > 15) {
            throw new RuntimeException('Login Tasy excede o limite de 15 caracteres.');
        }

        $connection = $this->getConnection();
        $this->verificarOrdemServico($numeroOs);

        // Primeiro tenta localizar a linha-placeholder original da procedure.
        // Nas reatribuições, localiza a linha já convertida pelo login de abertura.
        $sql = "
            SELECT NR_SEQUENCIA
            FROM (
                SELECT NR_SEQUENCIA,
                       CASE WHEN NM_USUARIO = 'jjmskraft' AND NM_USUARIO_EXEC = 'jmskraft' THEN 0 ELSE 1 END AS ORDEM
                FROM TASY.MAN_ORDEM_SERVICO_EXEC
                WHERE NR_SEQ_ORDEM = :numero_os
                  AND (
                        (NM_USUARIO = 'jjmskraft' AND NM_USUARIO_EXEC = 'jmskraft')
                        OR NM_USUARIO = :usuario_abertura
                  )
                ORDER BY ORDEM, NR_SEQUENCIA DESC
            )
            WHERE ROWNUM = 1
        ";
        $stmt = oci_parse($connection, $sql);
        if (!$stmt) {
            throw new RuntimeException('Erro ao localizar executor da OS: ' . $this->obterErroOracle($connection));
        }
        try {
            oci_bind_by_name($stmt, ':numero_os', $numeroOs, -1, \SQLT_INT);
            oci_bind_by_name($stmt, ':usuario_abertura', $loginAbertura, 15);
            if (!oci_execute($stmt)) {
                throw new RuntimeException('Erro ao consultar executor da OS: ' . $this->obterErroOracle($stmt));
            }
            $registro = oci_fetch_assoc($stmt);
        } finally {
            oci_free_statement($stmt);
        }

        if (!$registro || empty($registro['NR_SEQUENCIA'])) {
            throw new RuntimeException('Não foi encontrada a linha de executor criada pela integração para a OS ' . $numeroOs . '. Nenhuma alteração foi feita no executor.');
        }

        $sequenciaExecutor = (int) $registro['NR_SEQUENCIA'];
        $sqlUpdate = "
            UPDATE TASY.MAN_ORDEM_SERVICO_EXEC
               SET NM_USUARIO = :usuario_abertura,
                   NM_USUARIO_EXEC = :usuario_exec,
                   DT_ATUALIZACAO = SYSDATE
             WHERE NR_SEQUENCIA = :sequencia
               AND NR_SEQ_ORDEM = :numero_os
        ";
        $update = oci_parse($connection, $sqlUpdate);
        if (!$update) {
            throw new RuntimeException('Erro ao preparar atualização do executor: ' . $this->obterErroOracle($connection));
        }
        try {
            oci_bind_by_name($update, ':usuario_abertura', $loginAbertura, 15);
            oci_bind_by_name($update, ':usuario_exec', $loginTecnico, 15);
            oci_bind_by_name($update, ':sequencia', $sequenciaExecutor, -1, \SQLT_INT);
            oci_bind_by_name($update, ':numero_os', $numeroOs, -1, \SQLT_INT);
            if (!oci_execute($update, OCI_NO_AUTO_COMMIT)) {
                throw new RuntimeException('Falha ao atualizar executor da OS: ' . $this->obterErroOracle($update));
            }
            if (oci_num_rows($update) !== 1) {
                oci_rollback($connection);
                throw new RuntimeException('A atualização do executor não afetou exatamente uma linha da OS ' . $numeroOs . '.');
            }
            if (!oci_commit($connection)) {
                throw new RuntimeException('Não foi possível confirmar a atualização do executor da OS ' . $numeroOs . '.');
            }
        } finally {
            oci_free_statement($update);
        }

        return $this->verificarOrdemServico($numeroOs);
    }

    /**
     * Aceita uma ordem de serviço no Tasy.
     *
     * Altera o status de 1 (aberta) para 2 (em atendimento).
     * O estágio é enviado como 0 para preservar o estágio atual da OS.
     * A procedure ATUAL_MAN_ORDEM_SERVICO_ACEITE realiza COMMIT internamente.
     *
     * @return array Dados atualizados da OS.
     */
    public function aceitarOrdemServico(int $numeroOs): array
    {
        $connection = $this->getConnection();

        // Confere se a OS existe e está aberta antes de executar a procedure.
        $os = $this->verificarOrdemServico($numeroOs);

        // Idempotência: se já foi aceita, não executa a procedure novamente.
        if ((string) $os['IE_STATUS_ORDEM'] === '2') {
            return $os;
        }

        if ((string) $os['IE_STATUS_ORDEM'] !== '1') {
            throw new RuntimeException(
                'A OS ' . $numeroOs .
                ' não está aberta para aceite. Status atual: ' .
                $os['IE_STATUS_ORDEM']
            );
        }

        $sql = "
            BEGIN
                TASY.ATUAL_MAN_ORDEM_SERVICO_ACEITE(
                    NR_SEQUENCIA_P   => :numero_os,
                    NR_SEQ_ESTAGIO_P => :estagio
                );
            END;
        ";

        $stmt = oci_parse($connection, $sql);

        if (!$stmt) {
            throw new RuntimeException(
                'Erro ao preparar aceite da OS: ' .
                $this->obterErroOracle($connection)
            );
        }

        $estagio = 0;

        try {
            oci_bind_by_name(
                $stmt,
                ':numero_os',
                $numeroOs,
                -1,
                \SQLT_INT
            );

            oci_bind_by_name(
                $stmt,
                ':estagio',
                $estagio,
                -1,
                \SQLT_INT
            );

            // A procedure confirma a alteração com COMMIT próprio.
            if (!oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
                throw new RuntimeException(
                    'Falha ao aceitar OS no Tasy: ' .
                    $this->obterErroOracle($stmt)
                );
            }

        } finally {
            oci_free_statement($stmt);
        }

        // Confirma o status e os campos de aceite após a execução.
        $osAtualizada = $this->verificarOrdemServico($numeroOs);

        if ((string) $osAtualizada['IE_STATUS_ORDEM'] !== '2') {
            throw new RuntimeException(
                'A procedure foi executada, mas a OS não ficou com status 2.'
            );
        }

        return $osAtualizada;
    }

    /**
     * Atualiza integralmente a solução da OS com o conteúdo das tarefas do GLPI.
     *
     * A OS precisa estar aberta (1) ou em atendimento (2). O método não altera
     * status, tipo de solução ou dados de encerramento.
     */
    public function atualizarSolucaoOrdemServico(int $numeroOs, string $solucao): array
    {
        $solucao = trim($solucao);

        if ($numeroOs <= 0) {
            throw new RuntimeException('Número da OS inválido para atualização da solução.');
        }

        if ($solucao === '') {
            throw new RuntimeException('O texto da solução não pode estar vazio.');
        }

        // DS_SOLUCAO é armazenado em campo textual Oracle. Evita truncamento silencioso.
        if (function_exists('mb_strlen')) {
            if (mb_strlen($solucao, 'UTF-8') > 4000) {
                throw new RuntimeException('A solução excede o limite de 4.000 caracteres do campo DS_SOLUCAO.');
            }
        } elseif (strlen($solucao) > 4000) {
            throw new RuntimeException('A solução excede o limite de 4.000 bytes do campo DS_SOLUCAO.');
        }

        $connection = $this->getConnection();
        $os = $this->verificarOrdemServico($numeroOs);
        $status = (string) ($os['IE_STATUS_ORDEM'] ?? '');

        if (!in_array($status, ['1', '2'], true)) {
            throw new RuntimeException(
                'A solução só pode ser atualizada em OS aberta ou em atendimento. ' .
                'OS ' . $numeroOs . ' está com status ' . $status . '.'
            );
        }

        $sql = "
            UPDATE TASY.MAN_ORDEM_SERVICO
               SET DS_SOLUCAO = :solucao
             WHERE NR_SEQUENCIA = :numero_os
               AND IE_STATUS_ORDEM IN ('1', '2')
        ";

        $stmt = oci_parse($connection, $sql);
        if (!$stmt) {
            throw new RuntimeException(
                'Erro ao preparar atualização da solução da OS: ' .
                $this->obterErroOracle($connection)
            );
        }

        try {
            oci_bind_by_name($stmt, ':solucao', $solucao, 4000, SQLT_CHR);
            oci_bind_by_name($stmt, ':numero_os', $numeroOs, -1, SQLT_INT);

            if (!oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
                throw new RuntimeException(
                    'Falha ao atualizar a solução da OS ' . $numeroOs . ': ' .
                    $this->obterErroOracle($stmt)
                );
            }

            if (oci_num_rows($stmt) !== 1) {
                oci_rollback($connection);
                throw new RuntimeException(
                    'A atualização da solução não afetou exatamente uma OS. ' .
                    'A OS pode ter mudado de status durante a operação.'
                );
            }

            if (!oci_commit($connection)) {
                throw new RuntimeException(
                    'Não foi possível confirmar a atualização da solução da OS ' . $numeroOs . '.'
                );
            }
        } catch (Throwable $e) {
            oci_rollback($connection);
            throw $e;
        } finally {
            oci_free_statement($stmt);
        }

        return $this->verificarOrdemServico($numeroOs);
    }

    /**
     * Localiza o tipo de solução ativo "Outros" correspondente ao grupo
     * de trabalho da própria OS. Não utiliza código fixo de outro grupo.
     * Para o grupo 768, a opção validada na tela do Tasy é 1627 (Outros).
     */
    private function obterTipoSolucaoOutros(int $grupoTrabalho): int
    {
        if ($grupoTrabalho <= 0) {
            throw new RuntimeException('Grupo de trabalho inválido para localizar o tipo de solução Outros.');
        }

        $connection = $this->getConnection();
        $sql = "
            SELECT NR_SEQUENCIA
              FROM TASY.MAN_TIPO_SOLUCAO
             WHERE NR_SEQ_GRUPO_TRAB = :grupo_trabalho
               AND UPPER(TRIM(DS_SOLUCAO)) = 'OUTROS'
               AND IE_SITUACAO = 'A'
             ORDER BY NR_SEQUENCIA
        ";

        $stmt = oci_parse($connection, $sql);
        if (!$stmt) {
            throw new RuntimeException(
                'Erro ao preparar consulta do tipo de solução Outros: ' .
                $this->obterErroOracle($connection)
            );
        }

        try {
            oci_bind_by_name($stmt, ':grupo_trabalho', $grupoTrabalho, -1, SQLT_INT);

            if (!oci_execute($stmt)) {
                throw new RuntimeException(
                    'Erro ao consultar o tipo de solução Outros: ' .
                    $this->obterErroOracle($stmt)
                );
            }

            $registro = oci_fetch_assoc($stmt);
            if (!$registro || empty($registro['NR_SEQUENCIA'])) {
                throw new RuntimeException(
                    'Não existe tipo de solução ativo "Outros" para o grupo de trabalho ' .
                    $grupoTrabalho . '.'
                );
            }

            $sequencia = (int) $registro['NR_SEQUENCIA'];
            $segundo = oci_fetch_assoc($stmt);
            if ($segundo) {
                throw new RuntimeException(
                    'Há mais de um tipo de solução ativo "Outros" para o grupo de trabalho ' .
                    $grupoTrabalho . '. É necessário definir o registro correto no Tasy.'
                );
            }

            return $sequencia;
        } finally {
            oci_free_statement($stmt);
        }
    }

    /**
     * Localiza a causa de dano ativa "Defeito" compatível com o tipo
     * de solução selecionado para o grupo de trabalho da OS.
     * A associação é validada pela tabela MAN_CAUSA_DANO_TIPO_SOL.
     * Para o grupo 768 e tipo 1627, a opção validada na tela é 476 (Defeito).
     */
    private function obterCausaDanoDefeito(int $tipoSolucao, int $grupoTrabalho): int
    {
        if ($tipoSolucao <= 0 || $grupoTrabalho <= 0) {
            throw new RuntimeException('Tipo de solução ou grupo de trabalho inválido para localizar a causa Defeito.');
        }

        $connection = $this->getConnection();
        $sql = "
            SELECT DISTINCT C.NR_SEQUENCIA
              FROM TASY.MAN_CAUSA_DANO C
              JOIN TASY.MAN_CAUSA_DANO_TIPO_SOL CT
                ON CT.NR_SEQ_CAUSA_DANO = C.NR_SEQUENCIA
              JOIN TASY.MAN_TIPO_SOLUCAO S
                ON S.NR_SEQUENCIA = CT.NR_SEQ_TIPO_SOLUCAO
             WHERE UPPER(TRIM(C.DS_CAUSA)) = 'DEFEITO'
               AND C.IE_SITUACAO = 'A'
               AND (C.NR_SEQ_GRUPO_TRAB IS NULL OR C.NR_SEQ_GRUPO_TRAB = :grupo_trabalho)
               AND S.NR_SEQUENCIA = :tipo_solucao
               AND S.NR_SEQ_GRUPO_TRAB = :grupo_trabalho
               AND S.IE_SITUACAO = 'A'
        ";

        $stmt = oci_parse($connection, $sql);
        if (!$stmt) {
            throw new RuntimeException(
                'Erro ao preparar consulta da causa Defeito: ' . $this->obterErroOracle($connection)
            );
        }

        try {
            oci_bind_by_name($stmt, ':grupo_trabalho', $grupoTrabalho, -1, SQLT_INT);
            oci_bind_by_name($stmt, ':tipo_solucao', $tipoSolucao, -1, SQLT_INT);

            if (!oci_execute($stmt)) {
                throw new RuntimeException(
                    'Erro ao consultar a causa Defeito: ' . $this->obterErroOracle($stmt)
                );
            }

            $registro = oci_fetch_assoc($stmt);
            if (!$registro || empty($registro['NR_SEQUENCIA'])) {
                throw new RuntimeException(
                    'Não existe causa de dano ativa "Defeito" associada ao tipo de solução e grupo de trabalho da OS.'
                );
            }

            $sequencia = (int) $registro['NR_SEQUENCIA'];
            if (oci_fetch_assoc($stmt)) {
                throw new RuntimeException(
                    'Há mais de uma causa de dano "Defeito" compatível com o tipo de solução e grupo de trabalho. É necessário definir a correta no Tasy.'
                );
            }

            return $sequencia;
        } finally {
            oci_free_statement($stmt);
        }
    }

    /**
     * Encerra uma OS no Tasy utilizando a procedure oficial.
     *
     * Antes do encerramento, grava a solução formada pelas tarefas do GLPI,
     * o tipo "Outros" e a causa "Defeito", respeitando as opções disponíveis
     * para o grupo de trabalho da OS. A tela do Tasy confirmou que, no grupo
     * 768, os códigos são 1627 (Outros) e 476 (Defeito).
     * A procedure ENCERRAR_MAN_ORDEM_SERVICO atualiza o encerramento/status.
     *
     * @param int    $numeroOs    Número da OS no Tasy.
     * @param string $solucao     Texto concatenado das tarefas do GLPI.
     * @param string $usuarioTasy Login Tasy do usuário que abriu o chamado.
     * @return array Dados da OS após o encerramento.
     */
    public function encerrarOrdemServico(
        int $numeroOs,
        string $solucao,
        string $usuarioTasy
    ): array {
        $solucao = trim($solucao);
        $usuarioTasy = trim($usuarioTasy);

        if ($numeroOs <= 0) {
            throw new RuntimeException('Número da OS inválido para encerramento.');
        }
        if ($solucao === '') {
            throw new RuntimeException('Não é possível encerrar a OS sem uma solução registrada nas tarefas.');
        }
        if ($usuarioTasy === '') {
            throw new RuntimeException('Login Tasy do usuário de encerramento não informado.');
        }
        if (strlen($usuarioTasy) > 15) {
            throw new RuntimeException('Login Tasy excede o limite de 15 caracteres.');
        }
        if (function_exists('mb_strlen')) {
            if (mb_strlen($solucao, 'UTF-8') > 4000) {
                throw new RuntimeException('A solução excede o limite de 4.000 caracteres do campo DS_SOLUCAO.');
            }
        } elseif (strlen($solucao) > 4000) {
            throw new RuntimeException('A solução excede o limite de 4.000 bytes do campo DS_SOLUCAO.');
        }

        $connection = $this->getConnection();
        $os = $this->verificarOrdemServico($numeroOs);
        $status = (string) ($os['IE_STATUS_ORDEM'] ?? '');

        // Idempotência: não executa novamente a procedure em OS já encerrada.
        if ($status === '3') {
            return $os;
        }
        if (!in_array($status, ['1', '2'], true)) {
            throw new RuntimeException(
                'A OS ' . $numeroOs . ' não pode ser encerrada. Status atual: ' . $status . '.'
            );
        }

        $grupoTrabalho = (int) ($os['NR_GRUPO_TRABALHO'] ?? 0);
        $tipoSolucao = $this->obterTipoSolucaoOutros($grupoTrabalho);
        $causaDano = $this->obterCausaDanoDefeito($tipoSolucao, $grupoTrabalho);

        // Persiste solução, tipo e causa antes da procedure oficial de encerramento.
        $sqlAtualizacao = "
            UPDATE TASY.MAN_ORDEM_SERVICO
               SET DS_SOLUCAO = :solucao,
                   NR_SEQ_TIPO_SOLUCAO = :tipo_solucao,
                   NR_SEQ_CAUSA_DANO = :causa_dano
             WHERE NR_SEQUENCIA = :numero_os
               AND IE_STATUS_ORDEM IN ('1', '2')
        ";
        $update = oci_parse($connection, $sqlAtualizacao);
        if (!$update) {
            throw new RuntimeException(
                'Erro ao preparar dados de encerramento da OS: ' . $this->obterErroOracle($connection)
            );
        }

        try {
            oci_bind_by_name($update, ':solucao', $solucao, 4000, SQLT_CHR);
            oci_bind_by_name($update, ':tipo_solucao', $tipoSolucao, -1, SQLT_INT);
            oci_bind_by_name($update, ':causa_dano', $causaDano, -1, SQLT_INT);
            oci_bind_by_name($update, ':numero_os', $numeroOs, -1, SQLT_INT);

            if (!oci_execute($update, OCI_NO_AUTO_COMMIT)) {
                throw new RuntimeException(
                    'Falha ao gravar solução e tipo de solução da OS: ' . $this->obterErroOracle($update)
                );
            }
            if (oci_num_rows($update) !== 1) {
                throw new RuntimeException(
                    'A atualização prévia do encerramento não afetou exatamente uma OS.'
                );
            }
            if (!oci_commit($connection)) {
                throw new RuntimeException('Não foi possível confirmar a solução e o tipo de solução no Tasy.');
            }
        } catch (Throwable $e) {
            oci_rollback($connection);
            throw $e;
        } finally {
            oci_free_statement($update);
        }

        // Procedure oficial: assinatura confirmada via ALL_ARGUMENTS.
        $sqlEncerramento = "
            BEGIN
                TASY.ENCERRAR_MAN_ORDEM_SERVICO(
                    NR_SEQUENCIA_P => :numero_os,
                    NM_USUARIO_P   => :usuario
                );
            END;
        ";
        $stmt = oci_parse($connection, $sqlEncerramento);
        if (!$stmt) {
            throw new RuntimeException(
                'Erro ao preparar procedure de encerramento: ' . $this->obterErroOracle($connection)
            );
        }

        try {
            oci_bind_by_name($stmt, ':numero_os', $numeroOs, -1, SQLT_INT);
            oci_bind_by_name($stmt, ':usuario', $usuarioTasy, 15, SQLT_CHR);

            if (!oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
                throw new RuntimeException(
                    'Falha ao executar ENCERRAR_MAN_ORDEM_SERVICO para a OS ' . $numeroOs . ': ' .
                    $this->obterErroOracle($stmt)
                );
            }
        } finally {
            oci_free_statement($stmt);
        }

        $osEncerrada = $this->verificarOrdemServico($numeroOs);
        if ((string) ($osEncerrada['IE_STATUS_ORDEM'] ?? '') !== '3') {
            throw new RuntimeException(
                'A procedure foi executada, mas a OS ' . $numeroOs . ' não ficou com status 3.'
            );
        }
        if ((int) ($osEncerrada['NR_SEQ_TIPO_SOLUCAO'] ?? 0) !== $tipoSolucao) {
            throw new RuntimeException(
                'A OS foi encerrada, mas o tipo de solução "Outros" não foi confirmado na consulta final.'
            );
        }
        if ((int) ($osEncerrada['NR_SEQ_CAUSA_DANO'] ?? 0) !== $causaDano) {
            throw new RuntimeException(
                'A OS foi encerrada, mas a causa de dano "Defeito" não foi confirmada na consulta final.'
            );
        }
        if (trim((string) ($osEncerrada['DS_SOLUCAO'] ?? '')) === '') {
            throw new RuntimeException(
                'A OS foi encerrada, mas o campo DS_SOLUCAO retornou vazio na consulta final.'
            );
        }

        return $osEncerrada;
    }

    /**
     * Verifica se uma OS existe no Tasy.
     */
    public function verificarOrdemServico(int $numeroOs): array
    {
        $connection = $this->getConnection();

        $sql = "
            SELECT
                NR_SEQUENCIA,
                CD_PESSOA_SOLICITANTE,
                NR_SEQ_LOCALIZACAO,
                NR_SEQ_EQUIPAMENTO,
                DS_DANO_BREVE,
                NR_GRUPO_PLANEJ,
                NR_GRUPO_TRABALHO,
                IE_PRIORIDADE,
                IE_STATUS_ORDEM,
                NR_SEQ_ESTAGIO,
                NR_SEQ_TIPO_SOLUCAO,
                NR_SEQ_CAUSA_DANO,
                DS_SOLUCAO,
                DT_ACEITE_OS,
                DT_FIM_REAL,
                NM_USUARIO
            FROM TASY.MAN_ORDEM_SERVICO
            WHERE NR_SEQUENCIA = :numero_os
        ";

        $stmt = oci_parse($connection, $sql);

        if (!$stmt) {
            throw new RuntimeException(
                'Erro ao preparar consulta da OS: ' .
                $this->obterErroOracle($connection)
            );
        }

        try {
            oci_bind_by_name(
                $stmt,
                ':numero_os',
                $numeroOs,
                -1,
                \SQLT_INT
            );

            if (!oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
                throw new RuntimeException(
                    'Erro ao consultar OS no Tasy: ' .
                    $this->obterErroOracle($stmt)
                );
            }

            $registro = oci_fetch_assoc($stmt);

            if (!$registro) {
                throw new RuntimeException(
                    'OS ' . $numeroOs . ' não encontrada no Tasy.'
                );
            }

            return $registro;

        } finally {
            oci_free_statement($stmt);
        }
    }
}
