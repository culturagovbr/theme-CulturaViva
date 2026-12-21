<?php

namespace CulturaViva;

use MapasCulturais\App;
use MapasCulturais\Entities\Registration;
use Respect\Validation\Validator as v;

/**
 * CPF do responsável guardado na inscrição (campo do agente responsável com entityField cpf).
 */
final class RegistrationOwnerCpf
{
    /**
     * Troca na inscrição o CPF inválido pelo CPF válido do perfil do responsável, sem salvar.
     * Retorna true quando o CPF da inscrição fica válido ou vazio.
     */
    public static function fixFromOwner(Registration $registration, string $field_name): bool
    {
        $registration->opportunity->registerRegistrationMetadata();

        $registration_cpf = (string) $registration->$field_name;

        if ($registration_cpf === '' || v::cpf()->validate($registration_cpf)) {
            return true;
        }

        // Lê o cpf gravado no perfil, sem o valor do documento.
        $owner_cpf = (string) App::i()->em->getConnection()->fetchOne(
            "SELECT value FROM agent_meta WHERE object_id = :id AND key = 'cpf'",
            ['id' => $registration->owner->id]
        );

        if (!v::cpf()->validate($owner_cpf)) {
            return false;
        }

        $registration->$field_name = $owner_cpf;

        return true;
    }
}
