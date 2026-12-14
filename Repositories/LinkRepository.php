<?php
namespace TasyIntegration\Repositories;

use RuntimeException;
use Throwable;

class LinkRepository
{
    private const TABLE = 'glpi_plugin_tasyintegration_links';

    public function findByTicketId(int $ticketId): ?array
    {
        $this->validateId($ticketId);

        return $this->findOne(['tickets_id' => $ticketId]);
    }

    public function findByTasyOsId(int $tasyOsId): ?array
    {
        $this->validateId($tasyOsId);

        return $this->findOne(['tasy_os_id' => $tasyOsId]);
    }

    public function create(int $ticketId, int $tasyOsId): int
    {
        global $DB;

        $this->validateId($ticketId);
        $this->validateId($tasyOsId);

        if ($this->findByTicketId($ticketId) !== null) {
            throw new RuntimeException(
                "O chamado GLPI #{$ticketId} já possui um vínculo."
            );
        }

        if ($this->findByTasyOsId($tasyOsId) !== null) {
            throw new RuntimeException(
                "A OS Tasy #{$tasyOsId} já está vinculada."
            );
        }

        try {
            $success = $DB->insert(self::TABLE, [
                'tickets_id' => $ticketId,
                'tasy_os_id' => $tasyOsId
            ]);

            if (!$success) {
                throw new RuntimeException(
                    'Falha ao registrar o vínculo GLPI/Tasy.'
                );
            }

            return (int) $DB->insertId();

        } catch (Throwable $e) {
            throw new RuntimeException(
                'Erro ao criar vínculo: ' . $e->getMessage(),
                0,
                $e
            );
        }
    }

    private function findOne(array $criteria): ?array
    {
        global $DB;

        $iterator = $DB->request([
            'FROM' => self::TABLE,
            'WHERE' => $criteria,
            'LIMIT' => 1
        ]);

        foreach ($iterator as $row) {
            return $row;
        }

        return null;
    }

    private function validateId(int $id): void
    {
        if ($id <= 0) {
            throw new RuntimeException(
                'O identificador deve ser maior que zero.'
            );
        }
    }
}
