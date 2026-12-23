<?php

namespace CulturaViva\Tests;

use CulturaViva\RegistrationOwnerCpf;
use MapasCulturais\App;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Exceptions\Halt;
use PHPUnit\Framework\TestCase;

// Confere, contra o banco, a correção do CPF do responsável na inscrição e o bloqueio do campo em "Atualizar cadastro".
// Roda só com CULTURAVIVA_INTEGRATION=1 e HTTP_HOST do subsite; tudo acontece numa transação desfeita no fim.
class RegistrationOwnerCpfIntegrationTest extends TestCase
{
    private const CNPJ = '99.545.715/0001-97';
    private const CPF_PERFIL = '513.505.145-78';
    private const CPF_OUTRO = '452.787.393-80';

    private static ?App $app = null;

    public static function setUpBeforeClass(): void
    {
        $bootstrap = dirname(__DIR__, 4) . '/html/bootstrap.php';

        if (getenv('CULTURAVIVA_INTEGRATION') !== '1' || !file_exists($bootstrap)) {
            return;
        }

        require_once $bootstrap;
        self::$app = App::i();
    }

    protected function setUp(): void
    {
        if (!self::$app) {
            $this->markTestSkipped('Teste de integração: rodar com CULTURAVIVA_INTEGRATION=1 no container.');
        }

        self::$app->em->getConnection()->beginTransaction();
        self::$app->em->clear();
    }

    protected function tearDown(): void
    {
        if (!self::$app) {
            return;
        }

        $conn = self::$app->em->getConnection();
        while ($conn->isTransactionActive()) {
            $conn->rollBack();
        }
        self::$app->em->clear();
        self::$app->auth->authenticatedUser = null;

        while (!self::$app->isAccessControlEnabled()) {
            self::$app->enableAccessControl();
        }
    }

    private function conn()
    {
        return self::$app->em->getConnection();
    }

    private function cpfFieldName(): string
    {
        $id = $this->conn()->fetchOne("
            SELECT id FROM registration_field_configuration
            WHERE field_type = 'agent-owner-field'
                AND opportunity_id = :opportunity
                AND jsonb_extract_path_text(config::jsonb, 'entityField') = 'cpf'
        ", ['opportunity' => (int) self::$app->config['rcv.opportunityId']]);

        if (!$id) {
            $this->markTestSkipped('Formulário sem campo de CPF do responsável.');
        }

        return "field_{$id}";
    }

    // inscrição enviada cuja organização tem CNPJ, com o CPF do responsável preenchido
    private function fixture(): array
    {
        $field = $this->cpfFieldName();
        $row = $this->conn()->fetchAssociative("
            SELECT r.id, r.agent_id AS owner_id, a.user_id
            FROM registration r
            JOIN agent a ON a.id = r.agent_id
            JOIN agent_relation ar ON ar.object_type = 'MapasCulturais\Entities\Registration'
                AND ar.object_id = r.id AND ar.type = 'coletivo'
            JOIN agent_meta cnpj ON cnpj.object_id = ar.agent_id AND cnpj.key = 'cnpj' AND cnpj.value <> ''
            JOIN registration_meta cpf ON cpf.object_id = r.id AND cpf.key = :field
            WHERE r.opportunity_id = :opportunity AND r.status > 0
            ORDER BY r.id
            LIMIT 1
        ", ['field' => $field, 'opportunity' => (int) self::$app->config['rcv.opportunityId']]);

        if (!$row) {
            $this->markTestSkipped('Nenhuma inscrição enviada com organização com CNPJ e CPF do responsável.');
        }

        return ['field' => $field] + $row;
    }

    private function setRegistrationCpf(int $registration_id, string $field, ?string $value): void
    {
        $this->conn()->executeStatement("DELETE FROM registration_meta WHERE object_id = :id AND key = :key", ['id' => $registration_id, 'key' => $field]);

        if ($value !== null) {
            $this->conn()->executeStatement(
                "INSERT INTO registration_meta (id, object_id, key, value) VALUES (nextval('registration_meta_id_seq'), :id, :key, :value)",
                ['id' => $registration_id, 'key' => $field, 'value' => $value]
            );
        }
    }

    private function setOwnerCpf(int $agent_id, ?string $value): void
    {
        $this->conn()->executeStatement("DELETE FROM agent_meta WHERE object_id = :id AND key = 'cpf'", ['id' => $agent_id]);

        if ($value !== null) {
            $this->conn()->executeStatement(
                "INSERT INTO agent_meta (id, object_id, key, value) VALUES (nextval('agent_meta_id_seq'), :id, 'cpf', :value)",
                ['id' => $agent_id, 'value' => $value]
            );
        }
    }

    private function registrationCpf(int $registration_id, string $field): ?string
    {
        $value = $this->conn()->fetchOne("SELECT value FROM registration_meta WHERE object_id = :id AND key = :key", ['id' => $registration_id, 'key' => $field]);

        return $value === false ? null : $value;
    }

    private function lastRevisionId(int $registration_id): int
    {
        return (int) $this->conn()->fetchOne("
            SELECT COALESCE(MAX(id), 0) FROM entity_revision
            WHERE object_type = 'MapasCulturais\Entities\Registration' AND object_id = :id
        ", ['id' => $registration_id]);
    }

    private function revisionValue(int $revision_id, string $key)
    {
        $value = $this->conn()->fetchOne("
            SELECT d.value FROM entity_revision_data d
            JOIN entity_revision_revision_data rd ON rd.revision_data_id = d.id
            WHERE rd.revision_id = :revision AND d.key = :key
        ", ['revision' => $revision_id, 'key' => $key]);

        return $value === false ? null : json_decode($value);
    }

    // Carrega a inscrição com o responsável logado.
    private function registration(array $fixture): Registration
    {
        self::$app->em->clear();
        self::$app->auth->authenticatedUser = self::$app->repo('User')->find($fixture['user_id']);

        return self::$app->repo(Registration::class)->find($fixture['id']);
    }

    // Aplica a correção e salva a inscrição.
    private function fixAndSave(array $fixture): bool
    {
        $registration = $this->registration($fixture);
        $valid = RegistrationOwnerCpf::fixFromOwner($registration, $fixture['field']);

        self::$app->disableAccessControl();
        $registration->save(true);
        self::$app->enableAccessControl();

        return $valid;
    }

    // Executa o "Atualizar cadastro" como o responsável e devolve os campos editáveis gravados.
    private function atualizarCadastro(array $fixture): array
    {
        $app = self::$app;
        $app->em->clear();
        $app->auth->authenticatedUser = $app->repo('User')->find($fixture['user_id']);
        $app->response = new \Slim\Psr7\Response();

        $controller = $app->controller('site');
        $controller->data = ['registration' => ['id' => $fixture['id']]];

        try {
            $app->applyHookBoundTo($controller, 'POST(site.atualizar-cadastro)');
        } catch (Halt $e) {
        }

        $editable = $this->conn()->fetchOne("SELECT editable_fields FROM registration WHERE id = :id", ['id' => $fixture['id']]);

        return json_decode((string) $editable, true) ?: [];
    }

    function testTrocaCpfInvalidoPeloCpfDoPerfil(): void
    {
        $fixture = $this->fixture();
        $this->setRegistrationCpf($fixture['id'], $fixture['field'], self::CNPJ);
        $this->setOwnerCpf($fixture['owner_id'], self::CPF_PERFIL);
        $revision = $this->lastRevisionId($fixture['id']);

        $this->assertTrue($this->fixAndSave($fixture));
        $this->assertSame(self::CPF_PERFIL, $this->registrationCpf($fixture['id'], $fixture['field']));

        $last_revision = $this->lastRevisionId($fixture['id']);
        $this->assertGreaterThan($revision, $last_revision);
        $this->assertSame(self::CPF_PERFIL, $this->revisionValue($last_revision, $fixture['field']));
    }

    function testAceitaValorGuardadoEntreAspas(): void
    {
        $fixture = $this->fixture();
        $this->setRegistrationCpf($fixture['id'], $fixture['field'], '"' . self::CNPJ . '"');
        $this->setOwnerCpf($fixture['owner_id'], self::CPF_PERFIL);

        $this->assertTrue($this->fixAndSave($fixture));
        $this->assertSame(self::CPF_PERFIL, $this->registrationCpf($fixture['id'], $fixture['field']));
    }

    function testMantemCpfInvalidoQuandoPerfilNaoTemCpf(): void
    {
        $fixture = $this->fixture();
        $this->setRegistrationCpf($fixture['id'], $fixture['field'], self::CNPJ);
        $this->setOwnerCpf($fixture['owner_id'], null);

        $this->assertFalse($this->fixAndSave($fixture));
        $this->assertSame(self::CNPJ, $this->registrationCpf($fixture['id'], $fixture['field']));
    }

    function testMantemCpfInvalidoQuandoPerfilTemCnpjNoCpf(): void
    {
        $fixture = $this->fixture();
        $this->setRegistrationCpf($fixture['id'], $fixture['field'], self::CNPJ);
        $this->setOwnerCpf($fixture['owner_id'], self::CNPJ);

        $this->assertFalse($this->fixAndSave($fixture));
        $this->assertSame(self::CNPJ, $this->registrationCpf($fixture['id'], $fixture['field']));
    }

    function testNaoAlteraCpfValido(): void
    {
        $fixture = $this->fixture();
        $this->setRegistrationCpf($fixture['id'], $fixture['field'], self::CPF_OUTRO);
        $this->setOwnerCpf($fixture['owner_id'], self::CPF_PERFIL);
        $registration = $this->registration($fixture);

        $this->assertTrue(RegistrationOwnerCpf::fixFromOwner($registration, $fixture['field']));
        $this->assertSame(self::CPF_OUTRO, $registration->{$fixture['field']});
    }

    function testIgnoraCampoVazio(): void
    {
        $fixture = $this->fixture();
        $this->setRegistrationCpf($fixture['id'], $fixture['field'], null);
        $this->setOwnerCpf($fixture['owner_id'], self::CPF_PERFIL);
        $registration = $this->registration($fixture);

        $this->assertTrue(RegistrationOwnerCpf::fixFromOwner($registration, $fixture['field']));
        $this->assertEmpty($registration->{$fixture['field']});
    }

    function testAtualizarCadastroCorrigeETravaOCpf(): void
    {
        $fixture = $this->fixture();
        $this->setRegistrationCpf($fixture['id'], $fixture['field'], self::CNPJ);
        $this->setOwnerCpf($fixture['owner_id'], self::CPF_PERFIL);

        $editable = $this->atualizarCadastro($fixture);

        $this->assertNotEmpty($editable);
        $this->assertNotContains($fixture['field'], $editable);
        $this->assertSame(self::CPF_PERFIL, $this->registrationCpf($fixture['id'], $fixture['field']));
        $this->assertSame(self::CPF_PERFIL, $this->revisionValue($this->lastRevisionId($fixture['id']), $fixture['field']));
    }

    function testAtualizarCadastroLiberaCpfInvalidoSemCpfNoPerfil(): void
    {
        $fixture = $this->fixture();
        $this->setRegistrationCpf($fixture['id'], $fixture['field'], self::CNPJ);
        $this->setOwnerCpf($fixture['owner_id'], null);

        $editable = $this->atualizarCadastro($fixture);

        $this->assertContains($fixture['field'], $editable);
        $this->assertSame(self::CNPJ, $this->registrationCpf($fixture['id'], $fixture['field']));
    }

    function testAtualizarCadastroMantemTravaDoCpfValido(): void
    {
        $fixture = $this->fixture();
        $this->setRegistrationCpf($fixture['id'], $fixture['field'], self::CPF_OUTRO);
        $this->setOwnerCpf($fixture['owner_id'], self::CPF_PERFIL);

        $editable = $this->atualizarCadastro($fixture);

        $this->assertNotEmpty($editable);
        $this->assertNotContains($fixture['field'], $editable);
        $this->assertSame(self::CPF_OUTRO, $this->registrationCpf($fixture['id'], $fixture['field']));
    }

    function testCpfInvalidoLiberadoPodeSerCorrigidoNaTela(): void
    {
        $fixture = $this->fixture();
        $this->setRegistrationCpf($fixture['id'], $fixture['field'], self::CNPJ);
        $this->setOwnerCpf($fixture['owner_id'], null);
        $this->atualizarCadastro($fixture);

        $this->assertTrue(RegistrationOwnerCpf::canBeCorrected($this->registration($fixture), $fixture['field']));
    }

    function testCpfValidoContinuaTravadoNaTela(): void
    {
        $fixture = $this->fixture();
        $this->setRegistrationCpf($fixture['id'], $fixture['field'], self::CPF_OUTRO);
        $this->setOwnerCpf($fixture['owner_id'], self::CPF_PERFIL);
        $this->atualizarCadastro($fixture);

        $registration = $this->registration($fixture);
        $registration->editableFields = [...$registration->editableFields, $fixture['field']];

        $this->assertFalse(RegistrationOwnerCpf::canBeCorrected($registration, $fixture['field']));
    }

    function testCpfInvalidoForaDosCamposEditaveisContinuaTravadoNaTela(): void
    {
        $fixture = $this->fixture();
        $this->setRegistrationCpf($fixture['id'], $fixture['field'], self::CNPJ);

        $registration = $this->registration($fixture);
        $registration->editableFields = [];

        $this->assertFalse(RegistrationOwnerCpf::canBeCorrected($registration, $fixture['field']));
    }
}
