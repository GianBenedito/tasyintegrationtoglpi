<?php

require_once __DIR__ . '/Database/OracleConnection.php';
require_once __DIR__ . '/Services/TasyService.php';



/**
 * Instalação e atualização do plugin.
 *
 * As tabelas são gerenciadas manualmente nesta etapa.
 */
function plugin_tasyintegration_install()
{
    return true;
}

/**
 * Desinstalação do plugin.
 *
 * Não remove as tabelas para preservar os dados.
 */
function plugin_tasyintegration_uninstall()
{
    return true;
}


const TASYINTEGRATION_LINKS_TABLE = 'glpi_plugin_tasyintegration_links';
const TASYINTEGRATION_MAPPINGS_TABLE = 'glpi_plugin_tasyintegration_mappings';
const TASYINTEGRATION_ASSIGNMENTS_TABLE = 'glpi_plugin_tasyintegration_assignments';
const TASYINTEGRATION_LOCATION_MAPPINGS_TABLE = 'glpi_plugin_tasyintegration_location_mappings';

/** Registra mensagem no log do Apache com prefixo padronizado. */
function plugin_tasyintegration_log(string $message): void
{
    error_log('[TASY INTEGRATION] ' . $message);
}

/**
 * Converte imagens Base64 coladas na descrição em documentos reais do GLPI.
 *
 * Os documentos são vinculados ao chamado e a tag <img> passa a apontar
 * para o endpoint protegido de download do GLPI.
 *
 * Em caso de falha, a imagem Base64 é removida do conteúdo para impedir
 * que esse bloco seja enviado como texto para o Tasy.
 */
function plugin_tasyintegration_processar_imagens_base64(int $ticketId, string $conteudo, int $entitiesId): string
{
    global $DB, $CFG_GLPI;

    if ($ticketId <= 0 || !defined('GLPI_TMP_DIR')) {
        return $conteudo;
    }

    $houveAlteracao = false;

    $novoConteudo = preg_replace_callback(
        '~<img\b[^>]*>~is',
        static function (array $imgMatch) use (
            $ticketId,
            $entitiesId,
            &$houveAlteracao,
            $CFG_GLPI
        ): string {
            $tag = $imgMatch[0];

            if (!preg_match(
                '~\bsrc\s*=\s*(["\'])\s*data:image/(png|jpe?g|gif);base64,([^"\']+)\1~i',
                $tag,
                $srcMatch
            )) {
                return $tag;
            }

            $houveAlteracao = true;
            $mimeDeclarado = strtolower($srcMatch[2]);
            $base64 = preg_replace('/\s+/', '', $srcMatch[3]);
            $binario = base64_decode($base64, true);

            if ($binario === false || $binario === '') {
                plugin_tasyintegration_log("Imagem Base64 inválida no chamado GLPI #{$ticketId}.");
                return '[Imagem não anexada: conteúdo Base64 inválido]';
            }

            // Limite defensivo por imagem: 8 MiB decodificados.
            if (strlen($binario) > 8 * 1024 * 1024) {
                plugin_tasyintegration_log("Imagem excede 8 MiB no chamado GLPI #{$ticketId}; anexo ignorado.");
                return '[Imagem não anexada: tamanho acima de 8 MiB]';
            }

            $info = @getimagesizefromstring($binario);
            if ($info === false || empty($info['mime'])) {
                plugin_tasyintegration_log("Conteúdo não reconhecido como imagem no chamado GLPI #{$ticketId}.");
                return '[Imagem não anexada: formato inválido]';
            }

            $mimePermitidos = [
                'image/png'  => ['ext' => 'png',  'mime' => 'image/png'],
                'image/jpeg' => ['ext' => 'jpg',  'mime' => 'image/jpeg'],
                'image/gif'  => ['ext' => 'gif',  'mime' => 'image/gif'],
            ];
            $mimeReal = strtolower((string) $info['mime']);

            if (!isset($mimePermitidos[$mimeReal])) {
                plugin_tasyintegration_log("Formato {$mimeReal} não permitido para imagem do chamado GLPI #{$ticketId}.");
                return '[Imagem não anexada: formato não permitido]';
            }

            // Não confia apenas no MIME informado no atributo HTML.
            $mimeBase64 = ($mimeDeclarado === 'jpg' || $mimeDeclarado === 'jpeg')
                ? 'image/jpeg'
                : 'image/' . $mimeDeclarado;

            if ($mimeBase64 !== $mimeReal) {
                plugin_tasyintegration_log("MIME divergente na imagem do chamado GLPI #{$ticketId}; anexo ignorado.");
                return '[Imagem não anexada: tipo de arquivo divergente]';
            }

            try {
                $nomeArquivo = sprintf(
                    'tasy_ticket_%d_img_%s.%s',
                    $ticketId,
                    bin2hex(random_bytes(8)),
                    $mimePermitidos[$mimeReal]['ext']
                );
            } catch (Throwable $e) {
                plugin_tasyintegration_log("Não foi possível gerar nome temporário para imagem do chamado #{$ticketId}.");
                return '[Imagem não anexada: falha interna]';
            }

            $caminhoTemporario = rtrim(GLPI_TMP_DIR, '/') . '/' . $nomeArquivo;
            if (@file_put_contents($caminhoTemporario, $binario, LOCK_EX) === false) {
                plugin_tasyintegration_log("Falha ao gravar imagem temporária do chamado GLPI #{$ticketId}.");
                return '[Imagem não anexada: falha ao gravar arquivo]';
            }

            try {
                $documento = new Document();
                $documentId = (int) $documento->add([
                    'name'          => sprintf('Imagem do chamado GLPI #%d', $ticketId),
                    'comment'       => sprintf('Imagem colada na descrição do chamado GLPI #%d.', $ticketId),
                    'entities_id'   => max(0, $entitiesId),
                    'is_recursive'  => 0,
                    'itemtype'      => 'Ticket',
                    'items_id'      => $ticketId,
                    '_filename'     => [$nomeArquivo],
                ]);

                if ($documentId <= 0 || !$documento->getFromDB($documentId)) {
                    plugin_tasyintegration_log("GLPI não conseguiu criar documento para imagem do chamado #{$ticketId}.");
                    if (is_file($caminhoTemporario)) {
                        @unlink($caminhoTemporario);
                    }
                    return '[Imagem não anexada: GLPI recusou o documento]';
                }

                $rootDoc = isset($CFG_GLPI['root_doc']) ? rtrim((string) $CFG_GLPI['root_doc'], '/') : '';
                $src = $rootDoc . '/front/document.send.php?docid=' . $documentId
                    . '&itemtype=Ticket&items_id=' . $ticketId;

                plugin_tasyintegration_log("Imagem convertida em documento GLPI #{$documentId} e vinculada ao chamado #{$ticketId}.");

                return '<img src="' . htmlspecialchars($src, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                    . '" alt="Imagem anexada ao chamado" />';
            } catch (Throwable $e) {
                if (is_file($caminhoTemporario)) {
                    @unlink($caminhoTemporario);
                }
                plugin_tasyintegration_log(
                    "Erro ao anexar imagem ao chamado GLPI #{$ticketId}: " . $e->getMessage()
                );
                return '[Imagem não anexada: erro ao salvar no GLPI]';
            }
        },
        $conteudo
    );

    if (!is_string($novoConteudo)) {
        return $conteudo;
    }

    if ($houveAlteracao && $novoConteudo !== $conteudo) {
        // Atualização direta para não disparar novamente os hooks de Ticket.
        $DB->update('glpi_tickets', ['content' => $novoConteudo], ['id' => $ticketId]);
    }

    return $novoConteudo;
}

/**
 * Remove HTML e qualquer imagem Base64 antes de enviar a descrição ao Tasy.
 */
function plugin_tasyintegration_limpar_descricao_tasy(string $conteudo): string
{
    $conteudo = html_entity_decode($conteudo, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $conteudo = preg_replace('~<img\b[^>]*>~is', ' ', $conteudo);
    $conteudo = preg_replace('~data:image/[a-z0-9.+-]+;base64,[a-z0-9+/=\s]+~i', ' ', $conteudo);
    $conteudo = preg_replace('/<\s*br\s*\/?\s*>/i', ' ', $conteudo);
    $conteudo = strip_tags($conteudo);
    $conteudo = html_entity_decode($conteudo, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $conteudo = preg_replace('~data:image/[a-z0-9.+-]+;base64,[a-z0-9+/=\s]+~i', ' ', $conteudo);

    return trim((string) preg_replace('/\s+/', ' ', $conteudo));
}

/** Busca o vínculo de um chamado com a OS Tasy. */
function plugin_tasyintegration_get_link(int $ticketId): ?array
{
    global $DB;

    foreach ($DB->request([
        'FROM'  => TASYINTEGRATION_LINKS_TABLE,
        'WHERE' => ['tickets_id' => $ticketId],
        'LIMIT' => 1,
    ]) as $row) {
        return $row;
    }

    return null;
}

/** Busca o vínculo ativo entre a localização do GLPI e a localização do Tasy. */
function plugin_tasyintegration_get_location_mapping(int $locationId): ?array
{
    global $DB;

    if ($locationId <= 0) {
        return null;
    }

    foreach ($DB->request([
        'FROM'  => TASYINTEGRATION_LOCATION_MAPPINGS_TABLE,
        'WHERE' => [
            'locations_id'       => $locationId,
            'cd_estabelecimento' => 137,
            'is_active'          => 1,
        ],
        'LIMIT' => 1,
    ]) as $row) {
        return $row;
    }

    return null;
}

/**
 * Atualiza o vínculo pelo tickets_id e confirma os valores relendo o banco.
 * DBmysql::update() retorna sucesso da execução SQL, não quantidade de linhas alteradas.
 */
function plugin_tasyintegration_atualizar_link(int $ticketId, array $dados): array
{
    global $DB;

    $DB->update(TASYINTEGRATION_LINKS_TABLE, $dados, [
        'tickets_id' => $ticketId,
    ]);

    $link = plugin_tasyintegration_get_link($ticketId);
    if ($link === null) {
        throw new RuntimeException("Vínculo local do chamado GLPI #{$ticketId} não foi encontrado após o UPDATE.");
    }

    foreach ($dados as $campo => $valorEsperado) {
        $valorGravado = $link[$campo] ?? null;

        if ($valorEsperado === null) {
            $confere = ($valorGravado === null);
        } else {
            $confere = ((string) $valorGravado === (string) $valorEsperado);
        }

        if (!$confere) {
            throw new RuntimeException(
                "Falha ao confirmar a gravação do campo {$campo} no vínculo do chamado GLPI #{$ticketId}. " .
                "Esperado: " . var_export($valorEsperado, true) .
                "; gravado: " . var_export($valorGravado, true) . "."
            );
        }
    }

    return $link;
}

/**
 * Cria uma OS no Tasy quando um chamado é aberto no GLPI.
 * O registro pendente é criado antes de chamar o Oracle para impedir duplicidade.
 */
function plugin_tasyintegration_ticket_added($ticket): void
{
    global $DB;

    if (!$ticket instanceof Ticket) {
        plugin_tasyintegration_log('Hook de criação recebeu um objeto diferente de Ticket.');
        return;
    }

    $ticketId = (int) ($ticket->fields['id'] ?? 0);
    // Quem abriu é o usuário autenticado na sessão no momento da criação.
    // O solicitante do chamado é um papel separado e vem do campo do ticket.
    $criadorId = class_exists('Session') ? (int) \Session::getLoginUserID() : 0;
    $solicitanteId = (int) ($ticket->fields['users_id_recipient'] ?? 0);

    if ($ticketId <= 0 || $solicitanteId <= 0 || $criadorId <= 0) {
        plugin_tasyintegration_log(
            "Chamado #{$ticketId} sem criador autenticado ou solicitante válido; integração não iniciada. " .
            "Criador GLPI: {$criadorId}; solicitante GLPI: {$solicitanteId}."
        );
        return;
    }

    // Idempotência: se já existe vínculo, não cria outra OS.
    $linkExistente = plugin_tasyintegration_get_link($ticketId);
    if ($linkExistente !== null) {
        plugin_tasyintegration_log(
            "Chamado GLPI #{$ticketId} já possui registro de integração " .
            "(status: {$linkExistente['status_integracao']}); criação ignorada."
        );
        return;
    }

    // Reserva o chamado no banco antes de chamar o Tasy.
    $DB->insert(TASYINTEGRATION_LINKS_TABLE, [
        'tickets_id'        => $ticketId,
        'status_integracao' => 'pendente',
        'ie_status_ordem'   => '1',
        'date_creation'     => date('Y-m-d H:i:s'),
    ]);

    // No GLPI 10, insert() retorna true. O ID real vem de insertId().
    $linkId = (int) $DB->insertId();
    $linkReservado = plugin_tasyintegration_get_link($ticketId);

    if ($linkId <= 0 || $linkReservado === null || (int) ($linkReservado['id'] ?? 0) !== $linkId) {
        // Pode ser uma segunda execução concorrente que ganhou a restrição UNIQUE.
        if ($linkReservado !== null) {
            plugin_tasyintegration_log(
                "Chamado GLPI #{$ticketId} já possui reserva local (registro #{$linkReservado['id']}); criação ignorada."
            );
            return;
        }

        throw new RuntimeException("Não foi possível confirmar a reserva local do chamado GLPI #{$ticketId}.");
    }

    $tasy = null;
    $numeroOS = null;

    try {
        plugin_tasyintegration_log("Criando OS para o chamado GLPI #{$ticketId}.");

        // A localização da OS vem do mapeamento da localização escolhida no chamado GLPI.
        $locationId = (int) ($ticket->fields['locations_id'] ?? 0);
        if ($locationId <= 0) {
            throw new RuntimeException(
                "Chamado GLPI #{$ticketId} sem localização válida. A OS não será criada no Tasy."
            );
        }

        $locationMapping = plugin_tasyintegration_get_location_mapping($locationId);
        if ($locationMapping === null) {
            throw new RuntimeException(
                "A localização GLPI #{$locationId} não possui mapeamento ativo para o estabelecimento 137. " .
                "A OS não será criada no Tasy."
            );
        }

        $codigoLocalizacaoTasy = (int) ($locationMapping['nr_sequencia'] ?? 0);
        if ($codigoLocalizacaoTasy <= 0) {
            throw new RuntimeException(
                "O mapeamento da localização GLPI #{$locationId} possui NR_SEQUENCIA inválido. " .
                "A OS não será criada no Tasy."
            );
        }

        plugin_tasyintegration_log(
            "Chamado GLPI #{$ticketId}: localização GLPI #{$locationId} mapeada para Tasy NR_SEQUENCIA {$codigoLocalizacaoTasy}."
        );

        $tasy = new \TasyIntegration\Services\TasyService();

        // Solicitante/pessoa da OS: usuário informado como solicitante no GLPI.
        $pessoa = $tasy->localizarPessoaPorUsuarioGlpi($solicitanteId);
        $codigoPessoa = trim((string) ($pessoa['CD_PESSOA_FISICA'] ?? ''));

        // Usuário de abertura da OS: usuário autenticado que criou o chamado.
        $usuarioAbertura = $tasy->localizarUsuarioTasyPorUsuarioGlpi($criadorId);
        $loginAbertura = trim((string) ($usuarioAbertura['LOGIN_TASY'] ?? ''));
        if ($loginAbertura === '') {
            throw new RuntimeException('Login Tasy do usuário que abriu o chamado não encontrado.');
        }

        if ($codigoPessoa === '') {
            throw new RuntimeException('Código da pessoa física solicitante não encontrado no Tasy.');
        }

        $titulo = trim((string) ($ticket->fields['name'] ?? ''));
        if ($titulo === '') {
            $titulo = "Chamado GLPI #{$ticketId}";
        }

        // Converte imagens Base64 coladas na descrição em documentos do GLPI.
        $conteudoTicket = (string) ($ticket->fields['content'] ?? '');
        $conteudoTicket = plugin_tasyintegration_processar_imagens_base64(
            $ticketId,
            $conteudoTicket,
            (int) ($ticket->fields['entities_id'] ?? 0)
        );
        $ticket->fields['content'] = $conteudoTicket;

        // Para o Tasy, envia somente texto. Imagens permanecem anexadas ao chamado no GLPI.
        $descricao = plugin_tasyintegration_limpar_descricao_tasy($conteudoTicket);

        if (function_exists('mb_substr')) {
            $titulo = mb_substr($titulo, 0, 80, 'UTF-8');
            $descricao = mb_strcut($descricao, 0, 3900, 'UTF-8');
        } else {
            $titulo = substr($titulo, 0, 80);
            $descricao = substr($descricao, 0, 3900);
        }

        $numeroOS = $tasy->criarOrdemServico([
            'solicitante'      => $codigoPessoa,
            'usuario_abertura' => $loginAbertura,
            'localizacao'      => $codigoLocalizacaoTasy,
            'descricao_breve'  => $titulo,
            'descricao'        => $descricao,
        ]);

        plugin_tasyintegration_atualizar_link($ticketId, [
            'numero_os'              => (int) $numeroOS,
            'users_id_opener'        => $criadorId,
            'nm_usuario_tasy_opener' => $loginAbertura,
            'ie_status_ordem'        => '1',
            'status_integracao'      => 'sincronizada',
            'ds_erro'                => null,
        ]);

        plugin_tasyintegration_log("SUCESSO: GLPI #{$ticketId} vinculado à OS Tasy #{$numeroOS}.");

        // Pode haver técnico atribuído antes da conclusão deste hook.
        // Recalcula o responsável após a OS já possuir vínculo no GLPI.
        try {
            plugin_tasyintegration_atualizar_responsavel_local($ticketId);
        } catch (Throwable $e) {
            plugin_tasyintegration_log("OS criada, mas não foi possível processar o responsável inicial do chamado #{$ticketId}: " . $e->getMessage());
        }

    } catch (Throwable $e) {
        $mensagem = $e->getMessage();

        // Se o Tasy já retornou o número da OS, preserva o vínculo mesmo
        // quando uma etapa posterior do GLPI falhar. Isso evita perder a
        // referência de uma OS já confirmada pelo COMMIT interno do Tasy.
        $dadosErro = [
            'status_integracao' => 'erro',
            'ds_erro'           => $mensagem,
        ];
        if ($numeroOS !== null && (int) $numeroOS > 0) {
            $dadosErro['numero_os'] = (int) $numeroOS;
            $dadosErro['ie_status_ordem'] = '1';
        }

        try {
            plugin_tasyintegration_atualizar_link($ticketId, $dadosErro);
        } catch (Throwable $erroBanco) {
            plugin_tasyintegration_log(
                "Não foi possível registrar o erro/vínculo local do chamado #{$ticketId}: " .
                $erroBanco->getMessage()
            );
        }

        plugin_tasyintegration_log("ERRO no chamado GLPI #{$ticketId}: {$mensagem}");

    } finally {
        if ($tasy !== null) {
            $tasy->fecharConexao();
        }
    }
}

/** Retorna o mapeamento ativo de um usuário GLPI, se existir. */
function plugin_tasyintegration_get_mapping(int $usersId, bool $somenteAtivo = true): ?array
{
    global $DB;

    $where = ['users_id' => $usersId];
    if ($somenteAtivo) {
        $where['is_active'] = 1;
    }

    foreach ($DB->request([
        'FROM'  => TASYINTEGRATION_MAPPINGS_TABLE,
        'WHERE' => $where,
        'LIMIT' => 1,
    ]) as $row) {
        return $row;
    }

    return null;
}

/**
 * Obtém ou cria o mapeamento GLPI -> Tasy para um técnico.
 * O mapeamento é persistido para evitar consultar o Oracle em toda atribuição.
 */
function plugin_tasyintegration_obter_mapping_tecnico(int $usersId): array
{
    global $DB;

    $mapping = plugin_tasyintegration_get_mapping($usersId);
    if ($mapping !== null) {
        return $mapping;
    }

    $tasy = null;
    try {
        $tasy = new \TasyIntegration\Services\TasyService();
        $tecnico = $tasy->localizarTecnicoPorUsuarioGlpi($usersId);

        $dados = [
            'users_id'             => $usersId,
            'cd_pessoa_fisica'     => trim((string) ($tecnico['CD_PESSOA_FISICA'] ?? '')),
            'nm_usuario_tasy'      => trim((string) ($tecnico['LOGIN_TASY'] ?? '')),
            'nm_pessoa_fisica'     => trim((string) ($tecnico['NM_PESSOA_FISICA'] ?? '')),
            'cd_estabelecimento'   => (int) ($tecnico['CD_ESTABELECIMENTO'] ?? 137),
            'is_active'            => 1,
        ];

        if ($dados['cd_pessoa_fisica'] === '' || $dados['nm_usuario_tasy'] === '') {
            throw new RuntimeException('Consulta do Tasy não retornou código da pessoa e login do técnico.');
        }

        // A tabela possui UNIQUE(users_id). Se houver um registro antigo inativo,
        // reativa e atualiza esse registro em vez de tentar inserir outro.
        $mappingAntigo = plugin_tasyintegration_get_mapping($usersId, false);
        if ($mappingAntigo !== null) {
            $DB->update(TASYINTEGRATION_MAPPINGS_TABLE, $dados, [
                'id' => (int) $mappingAntigo['id'],
            ]);

            $mappingAtualizado = plugin_tasyintegration_get_mapping($usersId);
            if ($mappingAtualizado === null) {
                throw new RuntimeException('Não foi possível confirmar a atualização do mapeamento existente do técnico no GLPI.');
            }

            foreach ($dados as $campo => $valorEsperado) {
                if ((string) ($mappingAtualizado[$campo] ?? '') !== (string) $valorEsperado) {
                    throw new RuntimeException("Falha ao confirmar o campo {$campo} do mapeamento do técnico GLPI #{$usersId}.");
                }
            }

            return $mappingAtualizado;
        }

        $DB->insert(TASYINTEGRATION_MAPPINGS_TABLE, $dados);
        $mappingId = (int) $DB->insertId();

        // Confirma a inserção pela chave única do usuário, sem presumir o retorno de insert().
        $mappingGravado = plugin_tasyintegration_get_mapping($usersId);
        if ($mappingGravado === null || $mappingId <= 0 || (int) ($mappingGravado['id'] ?? 0) !== $mappingId) {
            // Pode ter ocorrido inserção concorrente. Busca novamente antes de falhar.
            if ($mappingGravado !== null) {
                return $mappingGravado;
            }
            throw new RuntimeException('Não foi possível confirmar a gravação do mapeamento do técnico no banco GLPI.');
        }

        return $mappingGravado;

    } finally {
        if ($tasy !== null) {
            $tasy->fecharConexao();
        }
    }
}

/** Retorna o primeiro técnico ainda atribuído ao chamado. */
function plugin_tasyintegration_primeiro_tecnico_ativo(int $ticketId): ?array
{
    global $DB;

    foreach ($DB->request([
        'SELECT' => ['id', 'users_id', 'date_assignment'],
        'FROM'   => TASYINTEGRATION_ASSIGNMENTS_TABLE,
        'WHERE'  => [
            'tickets_id' => $ticketId,
            'is_active'  => 1,
        ],
        'ORDER'  => ['date_assignment ASC', 'id ASC'],
        'LIMIT'  => 1,
    ]) as $row) {
        return $row;
    }

    return null;
}

/** Atualiza no banco GLPI o responsável escolhido e garante seu mapeamento Tasy. */
function plugin_tasyintegration_atualizar_responsavel_local(int $ticketId): void
{
    global $DB;

    $link = plugin_tasyintegration_get_link($ticketId);
    if ($link === null || empty($link['numero_os'])) {
        plugin_tasyintegration_log(
            "Chamado #{$ticketId} ainda não possui OS vinculada; responsável será sincronizado depois."
        );
        return;
    }

    $numeroOs = (int) $link['numero_os'];

    // Mantém no GLPI o primeiro técnico que continua atribuído.
    $primeiro = plugin_tasyintegration_primeiro_tecnico_ativo($ticketId);
    $usersId = $primeiro ? (int) $primeiro['users_id'] : 0;

    plugin_tasyintegration_atualizar_link($ticketId, [
        'users_id_tech' => $usersId > 0 ? $usersId : null,
    ]);

    // A OS deve permanecer aberta (status 1) enquanto não houver técnico.
    // Não consultar/aceitar a OS no Tasy antes de existir uma atribuição válida.
    if ($usersId <= 0) {
        plugin_tasyintegration_log(
            "OS #{$numeroOs} permanece aberta (status 1): chamado #{$ticketId} ainda não possui técnico atribuído."
        );
        return;
    }

    $tasy = null;

    try {
        $tasy = new \TasyIntegration\Services\TasyService();

        /*
         * ETAPA 1: com técnico válido atribuído, aceita a OS no Tasy.
         * A consulta ao Tasy é a fonte da verdade, não o status salvo no GLPI.
         */
        $situacao = $tasy->verificarOrdemServico($numeroOs);
        $statusAtual = (string) ($situacao['IE_STATUS_ORDEM'] ?? '');

        if ($statusAtual === '1') {
            $osAtualizada = $tasy->aceitarOrdemServico($numeroOs);
            $statusConfirmado = (string) ($osAtualizada['IE_STATUS_ORDEM'] ?? '');
        } elseif ($statusAtual === '2') {
            $statusConfirmado = '2';
        } else {
            throw new RuntimeException(
                "Não foi possível aceitar a OS Tasy #{$numeroOs}. Status atual: " .
                ($statusAtual !== '' ? $statusAtual : 'não identificado')
            );
        }

        if ($statusConfirmado !== '2') {
            throw new RuntimeException(
                "O Tasy não confirmou o status 2 para a OS #{$numeroOs}."
            );
        }

        // Persiste o aceite imediatamente. Falha posterior no executor não desfaz isso.
        plugin_tasyintegration_atualizar_link($ticketId, [
            'ie_status_ordem' => '2',
        ]);

        plugin_tasyintegration_log(
            "Status da OS Tasy #{$numeroOs} confirmado como 2 (em atendimento)."
        );

        // Com o técnico validado, atualiza o usuário previsto/executor no Tasy.
        $mapping = plugin_tasyintegration_obter_mapping_tecnico($usersId);
        $loginAbertura = trim((string) ($link['nm_usuario_tasy_opener'] ?? ''));
        $loginTecnico = trim((string) ($mapping['nm_usuario_tasy'] ?? ''));

        if ($loginAbertura === '' || $loginTecnico === '') {
            throw new RuntimeException(
                'Status da OS atualizado para 2, mas não foi possível identificar ' .
                'o login de abertura ou o login Tasy do técnico.'
            );
        }

        $tasy->atualizarExecutorOrdemServico(
            $numeroOs,
            $loginAbertura,
            $loginTecnico
        );

        plugin_tasyintegration_atualizar_link($ticketId, [
            'ie_status_ordem'   => '2',
            'status_integracao' => 'sincronizada',
            'ds_erro'           => null,
        ]);

        plugin_tasyintegration_log(
            "OS #{$numeroOs}: executor atualizado. Abertura: {$loginAbertura}; " .
            "técnico GLPI #{$usersId}, login Tasy {$loginTecnico}; status 2 confirmado."
        );

    } catch (Throwable $e) {
        // Preserva o status 2 se o aceite já foi confirmado, registrando a falha restante.
        plugin_tasyintegration_atualizar_link($ticketId, [
            'ie_status_ordem' => '2',
            'ds_erro'          => $e->getMessage(),
        ]);

        throw $e;

    } finally {
        if ($tasy !== null) {
            $tasy->fecharConexao();
        }
    }
}

/** Detecta a atribuição de um técnico no chamado. */
function plugin_tasyintegration_ticket_user_added($ticketUser): void
{
    global $DB;

    if (!$ticketUser instanceof Ticket_User) {
        return;
    }

    if ((int) ($ticketUser->fields['type'] ?? 0) !== CommonITILActor::ASSIGN) {
        return;
    }

    $ticketId = (int) ($ticketUser->fields['tickets_id'] ?? 0);
    $usersId = (int) ($ticketUser->fields['users_id'] ?? 0);
    if ($ticketId <= 0 || $usersId <= 0) {
        plugin_tasyintegration_log('Atribuição recebida sem chamado ou usuário válido.');
        return;
    }

    // Só registra como técnico quem possui correspondência válida com um
    // funcionário e usuário Tasy ativo no estabelecimento configurado.
    // Isso impede que fornecedores/usuários sem vínculo Tasy ocupem a
    // primeira posição do histórico de responsáveis.
    try {
        $mappingTecnico = plugin_tasyintegration_obter_mapping_tecnico($usersId);
    } catch (Throwable $e) {
        plugin_tasyintegration_log(
            "Atribuição ignorada para o usuário GLPI #{$usersId} no chamado #{$ticketId}: " .
            "não foi validado como técnico Tasy. " . $e->getMessage()
        );
        return;
    }

    // Evita duplicar o mesmo vínculo ativo se o hook for disparado novamente.
    $jaAtivo = false;
    foreach ($DB->request([
        'FROM'  => TASYINTEGRATION_ASSIGNMENTS_TABLE,
        'WHERE' => [
            'tickets_id' => $ticketId,
            'users_id'   => $usersId,
            'is_active'  => 1,
        ],
        'LIMIT' => 1,
    ]) as $row) {
        $jaAtivo = true;
        break;
    }

    if (!$jaAtivo) {
        $DB->insert(TASYINTEGRATION_ASSIGNMENTS_TABLE, [
            'tickets_id'      => $ticketId,
            'users_id'        => $usersId,
            'date_assignment' => date('Y-m-d H:i:s'),
            'is_active'       => 1,
        ]);
    }

    plugin_tasyintegration_log("Técnico atribuído: GLPI #{$ticketId} | usuário #{$usersId}.");

    try {
        plugin_tasyintegration_atualizar_responsavel_local($ticketId);
    } catch (Throwable $e) {
        plugin_tasyintegration_log("Falha ao processar técnico #{$usersId} do chamado #{$ticketId}: " . $e->getMessage());
    }
}

/** Detecta a remoção de um técnico e escolhe o próximo ainda atribuído. */
function plugin_tasyintegration_ticket_user_deleted($ticketUser): void
{
    global $DB;

    if (!$ticketUser instanceof Ticket_User) {
        return;
    }

    if ((int) ($ticketUser->fields['type'] ?? 0) !== CommonITILActor::ASSIGN) {
        return;
    }

    $ticketId = (int) ($ticketUser->fields['tickets_id'] ?? 0);
    $usersId = (int) ($ticketUser->fields['users_id'] ?? 0);
    if ($ticketId <= 0 || $usersId <= 0) {
        return;
    }

    $DB->update(TASYINTEGRATION_ASSIGNMENTS_TABLE, [
        'is_active'         => 0,
        'date_unassignment' => date('Y-m-d H:i:s'),
    ], [
        'tickets_id' => $ticketId,
        'users_id'   => $usersId,
        'is_active'  => 1,
    ]);

    plugin_tasyintegration_log("Técnico removido: GLPI #{$ticketId} | usuário #{$usersId}.");

    try {
        plugin_tasyintegration_atualizar_responsavel_local($ticketId);
    } catch (Throwable $e) {
        plugin_tasyintegration_log("Falha ao recalcular responsável do chamado #{$ticketId}: " . $e->getMessage());
    }
}

/**
 * Converte o conteúdo HTML de uma tarefa do GLPI em texto simples.
 */
function plugin_tasyintegration_limpar_texto_tarefa(string $conteudo): string
{
    $conteudo = html_entity_decode($conteudo, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $conteudo = preg_replace('/<\s*br\s*\/?\s*>/i', "\n", $conteudo);
    $conteudo = preg_replace('/<\s*\/\s*(p|div|li|tr|h[1-6])\s*>/i', "\n", $conteudo);
    $conteudo = strip_tags($conteudo);
    $conteudo = html_entity_decode($conteudo, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $conteudo = str_replace(["\r\n", "\r"], "\n", $conteudo);
    $linhas = array_map('trim', explode("\n", $conteudo));
    $conteudo = implode("\n", array_filter($linhas, static fn($linha) => $linha !== ''));

    return trim($conteudo);
}

/**
 * Reúne todas as tarefas do chamado em ordem cronológica, sem duplicar conteúdo.
 */
function plugin_tasyintegration_obter_texto_tarefas(int $ticketId): string
{
    global $DB;

    $partes = [];
    foreach ($DB->request([
        'SELECT' => ['id', 'date', 'content'],
        'FROM'   => 'glpi_tickettasks',
        'WHERE'  => ['tickets_id' => $ticketId],
        'ORDER'  => ['date ASC', 'id ASC'],
    ]) as $tarefa) {
        $texto = plugin_tasyintegration_limpar_texto_tarefa((string) ($tarefa['content'] ?? ''));
        if ($texto !== '') {
            $partes[] = $texto;
        }
    }

    return trim(implode("\n\n", $partes));
}

/**
 * Sincroniza o campo de solução da OS com o conjunto atual de tarefas do GLPI.
 * A substituição integral evita duplicar texto quando uma tarefa é editada.
 */
function plugin_tasyintegration_sincronizar_tarefas_tasy(int $ticketId): void
{
    $link = plugin_tasyintegration_get_link($ticketId);
    if ($link === null || empty($link['numero_os'])) {
        return;
    }

    // Não altera uma OS que já foi encerrada no Tasy.
    if ((string) ($link['ie_status_ordem'] ?? '') === '3') {
        plugin_tasyintegration_log("Tarefas do chamado #{$ticketId} não sincronizadas: OS já encerrada.");
        return;
    }

    $solucao = plugin_tasyintegration_obter_texto_tarefas($ticketId);
    if ($solucao === '') {
        plugin_tasyintegration_log("Chamado #{$ticketId} ainda não possui tarefa com conteúdo para enviar ao Tasy.");
        return;
    }

    $tasy = null;
    try {
        $tasy = new \TasyIntegration\Services\TasyService();
        $tasy->atualizarSolucaoOrdemServico((int) $link['numero_os'], $solucao);
        plugin_tasyintegration_log(
            "Solução da OS Tasy #{$link['numero_os']} atualizada com as tarefas do GLPI #{$ticketId}."
        );
    } catch (Throwable $e) {
        plugin_tasyintegration_log(
            "Erro ao sincronizar tarefas do chamado GLPI #{$ticketId} com o Tasy: " . $e->getMessage()
        );
    } finally {
        if ($tasy !== null) {
            $tasy->fecharConexao();
        }
    }
}

/** Disparado quando uma tarefa é criada no GLPI. */
function plugin_tasyintegration_ticket_task_added($task): void
{
    if (!$task instanceof TicketTask) {
        return;
    }

    $ticketId = (int) ($task->fields['tickets_id'] ?? 0);
    if ($ticketId > 0) {
        plugin_tasyintegration_sincronizar_tarefas_tasy($ticketId);
    }
}

/** Disparado quando uma tarefa é editada no GLPI. */
function plugin_tasyintegration_ticket_task_updated($task): void
{
    if (!$task instanceof TicketTask) {
        return;
    }

    $ticketId = (int) ($task->fields['tickets_id'] ?? 0);
    if ($ticketId > 0) {
        plugin_tasyintegration_sincronizar_tarefas_tasy($ticketId);
    }
}

/**
 * Ao fechar o chamado no GLPI, envia as tarefas e encerra a OS no Tasy.
 * A conclusão/solução digitada no campo próprio do GLPI é intencionalmente ignorada.
 */
function plugin_tasyintegration_ticket_updated($ticket): void
{
    global $DB;

    if (!$ticket instanceof Ticket) {
        return;
    }

    $ticketId = (int) ($ticket->fields['id'] ?? 0);
    $statusGlpi = (int) ($ticket->fields['status'] ?? 0);
    if ($ticketId <= 0 || $statusGlpi !== 5) {
        return;
    }

    $link = plugin_tasyintegration_get_link($ticketId);
    if ($link === null || empty($link['numero_os'])) {
        return;
    }

    if ((string) ($link['ie_status_ordem'] ?? '') === '3') {
        return;
    }

    $solucao = plugin_tasyintegration_obter_texto_tarefas($ticketId);
    if ($solucao === '') {
        plugin_tasyintegration_log(
            "Chamado GLPI #{$ticketId} foi fechado, mas não possui tarefa com conteúdo. " .
            "OS Tasy #{$link['numero_os']} permanece aberta para evitar encerramento sem solução."
        );
        return;
    }

    // A procedure do Tasy recebe o login do usuário que abriu a OS.
    // Esse login foi salvo no vínculo durante a criação do chamado.
    $loginAbertura = trim((string) ($link['nm_usuario_tasy_opener'] ?? ''));
    if ($loginAbertura === '') {
        $mensagem = 'Login Tasy do usuário de abertura não encontrado no vínculo.';
        plugin_tasyintegration_atualizar_link($ticketId, [
            'ds_erro' => $mensagem,
        ]);
        plugin_tasyintegration_log(
            "Chamado GLPI #{$ticketId} não pode encerrar a OS Tasy #{$link['numero_os']}: {$mensagem}"
        );
        return;
    }

    $tasy = null;
    try {
        $tasy = new \TasyIntegration\Services\TasyService();
        $tasy->encerrarOrdemServico(
            (int) $link['numero_os'],
            $solucao,
            $loginAbertura
        );

        plugin_tasyintegration_atualizar_link($ticketId, [
            'ie_status_ordem'   => '3',
            'status_integracao' => 'sincronizada',
            'ds_erro'           => null,
        ]);

        plugin_tasyintegration_log(
            "Chamado GLPI #{$ticketId} fechado: OS Tasy #{$link['numero_os']} encerrada com a solução formada pelas tarefas."
        );
    } catch (Throwable $e) {
        try {
            plugin_tasyintegration_atualizar_link($ticketId, [
                'ds_erro' => $e->getMessage(),
            ]);
        } catch (Throwable $erroBanco) {
            plugin_tasyintegration_log(
                "Também falhou ao registrar o erro no vínculo do chamado #{$ticketId}: " .
                $erroBanco->getMessage()
            );
        }
        plugin_tasyintegration_log(
            "Erro ao encerrar a OS Tasy #{$link['numero_os']} pelo fechamento do GLPI #{$ticketId}: " . $e->getMessage()
        );
    } finally {
        if ($tasy !== null) {
            $tasy->fecharConexao();
        }
    }
}

