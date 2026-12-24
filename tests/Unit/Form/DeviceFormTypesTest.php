<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\Form;

use Nowo\TimeTrackBundle\Form\DeviceDecisionType;
use Nowo\TimeTrackBundle\Form\DeviceUserCodeType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\Forms;
use Symfony\Component\Validator\Validation;

use function array_values;

/**
 * Device forms without FormKit (plain form factory): flat decision fields with per-action ids, the code field.
 */
final class DeviceFormTypesTest extends TestCase
{
    public function testDecisionFormPostsFlatFieldsWithTheBoundCsrfId(): void
    {
        $form = Forms::createFormFactory()->createNamed('', DeviceDecisionType::class, ['decision' => 'approve', 'request' => 'r-1'], ['csrf_token_id' => 'nowo_time_track_device/approve/r-1', 'id_suffix' => 'approve']);
        $view = $form->createView();

        self::assertSame('decision', $view->children['decision']->vars['full_name']);
        self::assertSame('request_approve', $view->children['request']->vars['id']);
        self::assertSame('nowo_time_track_device/approve/r-1', $form->getConfig()->getOption('csrf_token_id'));
        self::assertSame('', (new DeviceDecisionType())->getBlockPrefix());
    }

    /** Since 2.7.0: one checkbox per family, all ticked, posted as `families[]`. */
    public function testDecisionFormWithFamiliesWithoutFormKit(): void
    {
        $form = Forms::createFormFactory()->createNamed('', DeviceDecisionType::class, ['decision' => 'approve', 'request' => 'r-1'], ['csrf_token_id' => 'x', 'id_suffix' => 'approve', 'families' => ['Time tracking (timer:read)' => 'time', 'Chat (Read)' => 'chat'], 'csrf_protection' => false]);
        $view = $form->createView();

        self::assertSame('families[]', $view->children['families']->children[0]->vars['full_name']);
        self::assertSame(['time', 'chat'], $form->get('families')->getData());
        $form->submit(['decision' => 'approve', 'request' => 'r-1', 'families' => ['chat']]);
        self::assertTrue($form->isValid());
        self::assertSame(['chat'], array_values((array) $form->get('families')->getData()));
    }

    /** Since 2.14.0 (audit ZOD-v-L1): the families shown as needing a confirmation, in a flat hidden field. */
    public function testDecisionFormWithTheConfirmationsWithoutFormKit(): void
    {
        $form = Forms::createFormFactory()->createNamed('', DeviceDecisionType::class, ['decision' => 'approve', 'request' => 'r-1'], ['csrf_token_id' => 'x', 'id_suffix' => 'approve', 'confirmations' => 'vault', 'csrf_protection' => false]);
        $view = $form->createView();

        self::assertSame(DeviceDecisionType::CONFIRMATIONS, $view->children[DeviceDecisionType::CONFIRMATIONS]->vars['full_name']);
        self::assertSame('vault', $view->children[DeviceDecisionType::CONFIRMATIONS]->vars['value']);
        $form->submit(['decision' => 'approve', 'request' => 'r-1', DeviceDecisionType::CONFIRMATIONS => '']);
        self::assertTrue($form->isValid());
        self::assertFalse(Forms::createFormFactory()->createNamed('', DeviceDecisionType::class, null, ['csrf_token_id' => 'x'])->has(DeviceDecisionType::CONFIRMATIONS), 'no field without the option');
    }

    /** Since 2.16.0 (audit ZPK-2): the scopes the page shows, in a flat hidden field. */
    public function testDecisionFormWithTheShownScopesWithoutFormKit(): void
    {
        $form = Forms::createFormFactory()->createNamed('', DeviceDecisionType::class, ['decision' => 'approve', 'request' => 'r-1'], ['csrf_token_id' => 'x', 'id_suffix' => 'approve', 'shown_scopes' => '{"chat":["chat:read"]}', 'csrf_protection' => false]);
        $view = $form->createView();

        self::assertSame(DeviceDecisionType::SHOWN_SCOPES, $view->children[DeviceDecisionType::SHOWN_SCOPES]->vars['full_name']);
        self::assertSame('{"chat":["chat:read"]}', $view->children[DeviceDecisionType::SHOWN_SCOPES]->vars['value']);
        $form->submit(['decision' => 'approve', 'request' => 'r-1', DeviceDecisionType::SHOWN_SCOPES => '{}']);
        self::assertTrue($form->isValid());
        self::assertFalse(Forms::createFormFactory()->createNamed('', DeviceDecisionType::class, null, ['csrf_token_id' => 'x'])->has(DeviceDecisionType::SHOWN_SCOPES), 'no field without the option');
    }

    public function testUserCodeForm(): void
    {
        $form = Forms::createFormFactoryBuilder()->addExtension(new ValidatorExtension(Validation::createValidator()))->getFormFactory()->create(DeviceUserCodeType::class, ['user_code' => 'BCDF-GHJK']);
        $view = $form->createView();

        self::assertSame('device_code[user_code]', $view->children['user_code']->vars['full_name']);
        self::assertSame('nowo_time_track_device/lookup', $form->getConfig()->getOption('csrf_token_id'));
    }
}
