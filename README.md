# Tasy Integration for GLPI

Integração entre **GLPI 10** e **Tasy (Oracle Database)** para automatizar o fluxo de ordens de serviço, conectando o gerenciamento de chamados de TI à gestão de serviços do sistema hospitalar.

## Sobre o projeto

O `tasyintegration` é um plugin desenvolvido em PHP para integrar o GLPI ao sistema Tasy, utilizando conexão Oracle por meio da extensão OCI8.

A proposta é reduzir atividades manuais e manter o fluxo de atendimento de TI integrado entre as duas plataformas.

A integração permite que chamados registrados no GLPI sejam vinculados a ordens de serviço no Tasy, mantendo informações e atualizações sincronizadas conforme as regras implementadas no plugin.

## Funcionalidades

- **Abertura de ordens de serviço:** criação de OS no Tasy a partir de chamados do GLPI.
- **Vínculo entre chamados e OS:** armazenamento da relação entre os registros das duas plataformas.
- **Mapeamento de usuários:** associação dos usuários do GLPI aos respectivos registros no Tasy.
- **Mapeamento de unidades e localizações:** conversão das localizações do GLPI para os códigos correspondentes no Tasy.
- **Atribuição de técnicos:** associação dos responsáveis pelo atendimento.
- **Aceite de ordens de serviço:** integração do processo de aceite e transição de status.
- **Atualização de atendimento:** tratamento de tarefas, soluções e encerramento de chamados.
- **Tratamento de imagens:** suporte ao processamento de imagens em Base64.
- **Logs:** registro de eventos e informações para auxiliar no diagnóstico de falhas.

## Arquitetura

A integração utiliza uma arquitetura baseada em PHP, com o GLPI como origem dos chamados e o Oracle do Tasy como destino das operações.

```text
              GLPI
               |
               | Chamado / Atualizações
               |
       Plugin Tasy Integration
               |
       +-------+--------+
       |                |
   Repositories      Services
       |                |
       +-------+--------+
               |
          OCI8 / PHP
               |
               |
        Oracle Database
               |
              Tasy
```

O plugin também utiliza o banco de dados do próprio GLPI para armazenar vínculos e mapeamentos necessários à integração.

## Tecnologias utilizadas

| Tecnologia | Finalidade |
|---|---|
| PHP | Desenvolvimento do plugin |
| GLPI 10 | Gerenciamento de chamados |
| Oracle Database | Banco de dados do Tasy |
| OCI8 | Comunicação entre PHP e Oracle |
| MySQL/MariaDB | Persistência auxiliar no GLPI |

## Estrutura do projeto

```text
tasyintegration/
├── Database/
│   └── OracleConnection.php
├── Repositories/
│   ├── LinkRepository.php
│   └── OrdemServicoRepository.php
├── Services/
│   ├── OrdemServicoService.php
│   └── TasyService.php
├── api/
│   └── criar_os.php
├── files/
├── hook.php
└── setup.php
```

A estrutura pode variar conforme a versão do plugin.

## Requisitos

- GLPI 10.x
- PHP 8.1 ou superior, conforme compatibilidade do ambiente
- Extensão PHP OCI8 habilitada
- Oracle Instant Client instalado
- Acesso de rede ao banco Oracle do Tasy
- Permissões adequadas para as operações utilizadas no banco Oracle
- Permissões de criação e manipulação das tabelas auxiliares no banco do GLPI

## Configuração da conexão Oracle

Por segurança, as credenciais do Oracle devem permanecer fora do diretório do plugin e não devem ser versionadas no Git.

O arquivo de configuração utilizado pelo ambiente é:

```text
/etc/ame-tasy/oracle.php
```

Exemplo de configuração:

```php
<?php

return [
    'host'     => 'HOST_OU_IP_DO_ORACLE',
    'port'     => 1521,
    'sid'      => 'SID_DO_TASY',
    'username' => 'USUARIO_ORACLE',
    'password' => 'SENHA_ORACLE',
];
```

Ajuste os valores de acordo com o ambiente de instalação.

**Importante:** nunca publique credenciais reais, endereços internos ou arquivos de configuração de produção no repositório.

## Instalação

1. Copie a pasta do plugin para o diretório de plugins do GLPI:

   ```text
   glpi/plugins/tasyintegration/
   ```

2. Configure a conexão Oracle no arquivo externo:

   ```text
   /etc/ame-tasy/oracle.php
   ```

3. Verifique se a extensão OCI8 está habilitada no PHP utilizado pelo Apache.

4. Confira as permissões de leitura do arquivo de configuração e de escrita nos diretórios utilizados para logs.

5. Acesse a administração de plugins do GLPI.

6. Instale e habilite o plugin, conforme os procedimentos disponíveis na versão utilizada.

7. Configure os mapeamentos necessários entre usuários, unidades, localizações e técnicos.

8. Realize testes controlados de abertura e atualização de ordens de serviço.

## Persistência auxiliar

O plugin utiliza tabelas próprias no banco de dados do GLPI para manter informações de integração.

Entre elas:

- `glpi_plugin_tasyintegration_links`: relacionamento entre chamados do GLPI e ordens de serviço do Tasy.
- `glpi_plugin_tasyintegration_mappings`: mapeamentos auxiliares.
- `glpi_plugin_tasyintegration_assignments`: associações de responsáveis.
- `glpi_plugin_tasyintegration_location_mappings`: relacionamento entre localizações e unidades.

As estruturas devem ser conferidas na versão efetivamente instalada do plugin antes de qualquer implantação.

## Segurança

Alguns cuidados importantes para implantação:

- Manter credenciais Oracle fora do diretório público do servidor.
- Não versionar arquivos com senhas, tokens ou dados de produção.
- Restringir as permissões do arquivo de configuração.
- Limitar as permissões do usuário Oracle às operações necessárias.
- Proteger os arquivos de log contra acesso público.
- Validar as operações em ambiente de homologação antes de utilizar em produção.

## Status do projeto

O projeto foi desenvolvido para atender a um cenário real de integração entre o GLPI e o Tasy.

A implantação em outros ambientes depende da compatibilidade das versões, das estruturas Oracle disponíveis, das permissões concedidas e das particularidades de cada instalação do Tasy.

**Atenção:** este projeto não é um produto oficial da GLPI ou da Philips/Tasy. A integração depende das configurações e estruturas específicas do ambiente de destino.

## Autor

Desenvolvido por **Gian Henrique Benedito**.

Projeto voltado à integração de sistemas, automação de processos e desenvolvimento de soluções para infraestrutura e suporte de TI na área da saúde.
