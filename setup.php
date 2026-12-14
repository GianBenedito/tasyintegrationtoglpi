<?php

define('PLUGIN_TASYINTEGRATION_VERSION', '2.3.0');
define('PLUGIN_TASYINTEGRATION_MIN_GLPI_VERSION', '10.0.0');
define('PLUGIN_TASYINTEGRATION_MAX_GLPI_VERSION', '10.1.0');

/**
 * Inicialização do plugin.
 */
function plugin_init_tasyintegration()
{
    global $PLUGIN_HOOKS;

    $PLUGIN_HOOKS['csrf_compliant']['tasyintegration'] = true;

    $PLUGIN_HOOKS['item_add']['tasyintegration'] = [
        'Ticket'      => 'plugin_tasyintegration_ticket_added',
        'Ticket_User' => 'plugin_tasyintegration_ticket_user_added',
        'TicketTask'  => 'plugin_tasyintegration_ticket_task_added',
    ];

    $PLUGIN_HOOKS['item_update']['tasyintegration'] = [
        'Ticket'     => 'plugin_tasyintegration_ticket_updated',
        'TicketTask' => 'plugin_tasyintegration_ticket_task_updated',
    ];

    $PLUGIN_HOOKS['item_delete']['tasyintegration'] = [
        'Ticket_User' => 'plugin_tasyintegration_ticket_user_deleted',
    ];
}

/**
 * Informações do plugin.
 */
function plugin_version_tasyintegration()
{
    return [
        'name'         => 'Integração Tasy',
        'version'      => PLUGIN_TASYINTEGRATION_VERSION,
        'author'       => 'AME São João da Boa Vista',
        'license'      => 'GPL-3.0',
        'homepage'     => '',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_TASYINTEGRATION_MIN_GLPI_VERSION,
                'max' => PLUGIN_TASYINTEGRATION_MAX_GLPI_VERSION,
            ],
        ],
    ];
}

/**
 * Verificação dos requisitos.
 */
function plugin_tasyintegration_check_prerequisites()
{
    if (!extension_loaded('oci8')) {
        echo 'A extensão OCI8 do PHP não está habilitada.';
        return false;
    }

    return true;
}

/**
 * Verificação da configuração.
 */
function plugin_tasyintegration_check_config($verbose = false)
{
    return true;
}
