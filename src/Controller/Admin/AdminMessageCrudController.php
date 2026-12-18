<?php

namespace App\Controller\Admin;

use App\Entity\Admin;
use App\Entity\AdminMessage;
use App\Enum\MessageDisplayType;
use App\Enum\MessagePriority;
use App\Enum\MessageTargetType;
use App\Message\ResolveAdminMessageAudienceForPushMessage;
use App\Repository\MessageDeliveryRepository;
use App\Service\AdminMessageService;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\CodeEditorField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Authoring UI for server-driven announcements.
 *
 * persistEntity()/updateEntity() are the single chokepoint where admin-authored HTML enters
 * the system — both sanitise before writing, so admin_message.body_html only ever holds
 * allowlisted markup and the API can emit it verbatim.
 */
class AdminMessageCrudController extends AbstractCrudController
{
    public function __construct(
        private readonly AdminMessageService $adminMessageService,
        private readonly MessageDeliveryRepository $deliveryRepository,
        private readonly MessageBusInterface $messageBus,
    ) {}

    public static function getEntityFqcn(): string
    {
        return AdminMessage::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Message')
            ->setEntityLabelInPlural('Messages')
            ->setDefaultSort(['createdAt' => 'DESC'])
            ->setSearchFields(['title', 'bodyHtml']);
    }

    public function configureFields(string $pageName): iterable
    {
        yield IdField::new('id')->hideOnForm()->hideOnIndex();
        yield TextField::new('title');

        yield CodeEditorField::new('bodyHtml', 'Body')
            ->setLanguage('js')
            ->setNumOfRows(12)
            ->hideOnIndex()
            ->setHelp(self::bodyHelp());

        yield ChoiceField::new('priority')
            ->setFormType(EnumType::class)
            ->setFormTypeOptions(['class' => MessagePriority::class])
            ->formatValue(static fn ($value, $entity) => $entity?->getPriority()->name)
            ->setHelp('Higher priority is served first.');

        yield ChoiceField::new('displayType', 'Display')
            ->setFormType(EnumType::class)
            ->setFormTypeOptions(['class' => MessageDisplayType::class])
            ->setHelp(sprintf(
                'The poll endpoint returns at most %d blocking modal plus %d other messages per request.',
                AdminMessageService::MAX_BLOCKING,
                AdminMessageService::MAX_NON_BLOCKING,
            ));

        yield ChoiceField::new('targetType', 'Target')
            ->setFormType(EnumType::class)
            ->setFormTypeOptions(['class' => MessageTargetType::class])
            ->setHelp('Broadcast ignores the fields below. Group segmented uses Audience Groups; Direct club uses Target Club. Direct user uses Target User (normally sent from a user\'s page with Notify).');

        yield AssociationField::new('audienceGroups', 'Audience Groups')
            ->setFormTypeOption('by_reference', false)
            ->hideOnIndex()
            ->setHelp('Used only when Target is "group segmented". A club receives the message if it matches ANY group.');

        yield AssociationField::new('targetClub', 'Target Club')
            ->hideOnIndex()
            ->setHelp('Used only when Target is "direct club".');

        yield AssociationField::new('targetUser', 'Target User')
            ->hideOnIndex()
            ->autocomplete()
            ->setFormTypeOption('choice_label', 'email')
            ->formatValue(static fn ($v, AdminMessage $m): ?string => $m->getTargetUser()?->getEmail())
            ->setHelp('Used only when Target is "direct user": shows on whichever club this account plays next, so it still arrives after their clubs are sold.');

        yield BooleanField::new('isActive', 'Active')
            ->setHelp('Inactive messages are never delivered, regardless of the validity window.');

        yield BooleanField::new('sendAsPush', 'Also send as push')
            ->setHelp('Sends an OS push notification to every matching device, once, in addition to the normal poll delivery — fires the first time this message is saved Active with this checked. Re-saving afterward does not resend it.');

        yield TextField::new('pushTitle', 'Push title')
            ->hideOnIndex()
            ->setRequired(false)
            ->setFormTypeOption('attr', ['maxlength' => 100])
            ->setHelp('Optional. The headline on the phone notification, e.g. "Build My Club 1.3.2 is here". Blank uses the message title.');

        yield TextField::new('pushText', 'Push text')
            ->hideOnIndex()
            ->setRequired(false)
            ->setFormTypeOption('attr', ['maxlength' => 255])
            ->setHelp('Optional. The line under the headline, e.g. "Update from Google Play to keep getting new features and fixes." Blank uses the body with formatting removed. Only used when "Also send as push" is ticked.');

        yield DateTimeField::new('pushSentAt', 'Push sent at')
            ->setFormat('yyyy-MM-dd HH:mm')
            ->onlyOnDetail()
            ->setHelp('Null means the push has not fired yet (either "Also send as push" is off, or the message has never been saved Active with it on).');

        yield DateTimeField::new('validFrom')->setFormat('yyyy-MM-dd HH:mm');
        yield DateTimeField::new('validUntil')
            ->setFormat('yyyy-MM-dd HH:mm')
            ->setHelp('Leave empty for no expiry.');

        yield TextField::new('deliveryStats', 'Deliveries')
            ->onlyOnDetail()
            ->formatValue(fn ($value, ?AdminMessage $entity) => $entity === null
                ? '—'
                : $this->formatDeliveryStats($entity));

        yield AssociationField::new('createdBy', 'Author')->hideOnForm();
        yield DateTimeField::new('createdAt')->setFormat('yyyy-MM-dd HH:mm')->hideOnForm();
    }

    public function persistEntity(EntityManagerInterface $entityManager, $entityInstance): void
    {
        if ($entityInstance instanceof AdminMessage) {
            $this->sanitizeBody($entityInstance);

            $author = $this->getUser();

            if ($entityInstance->getCreatedBy() === null && $author instanceof Admin) {
                $entityInstance->setCreatedBy($author);
            }
        }

        parent::persistEntity($entityManager, $entityInstance);

        if ($entityInstance instanceof AdminMessage) {
            $this->dispatchPushIfDue($entityInstance, $entityManager);
        }
    }

    public function updateEntity(EntityManagerInterface $entityManager, $entityInstance): void
    {
        if ($entityInstance instanceof AdminMessage) {
            $this->sanitizeBody($entityInstance);
        }

        parent::updateEntity($entityManager, $entityInstance);

        if ($entityInstance instanceof AdminMessage) {
            $this->dispatchPushIfDue($entityInstance, $entityManager);
        }
    }

    private function sanitizeBody(AdminMessage $message): void
    {
        $message->setBodyHtml($this->adminMessageService->sanitize($message->getBodyHtml()));
    }

    /**
     * Fires the push-resolution dispatch exactly once per message — the first time it's saved
     * Active with "send as push" checked. pushSentAt is the guard against every later re-save
     * resending it. Dispatched (not resolved inline) so a large broadcast's audience
     * resolution never blocks this admin's save request — see
     * ResolveAdminMessageAudienceForPushMessageHandler.
     */
    private function dispatchPushIfDue(AdminMessage $message, EntityManagerInterface $entityManager): void
    {
        if (!$message->isActive() || !$message->isSendAsPush() || $message->getPushSentAt() !== null) {
            return;
        }

        $message->markPushSent(new \DateTimeImmutable());
        $entityManager->flush();

        $this->messageBus->dispatch(new ResolveAdminMessageAudienceForPushMessage((string) $message->getId()));
    }

    private function formatDeliveryStats(AdminMessage $message): string
    {
        $counts = $this->deliveryRepository->countByMessageGroupedByStatus($message);

        if ($counts === []) {
            return 'Not yet delivered';
        }

        $parts = [];

        foreach ($counts as $status => $total) {
            $parts[] = sprintf('%s: %d', $status, $total);
        }

        return implode(' · ', $parts);
    }

    /** Raw HTML, rendered by EasyAdmin's setHelp(). */
    private static function bodyHelp(): string
    {
        return <<<HTML
            Saved content is <strong>sanitised on write</strong>. Only these tags survive:
            <code>p</code>, <code>strong</code>, <code>em</code>, <code>ul</code>, <code>ol</code>,
            <code>li</code>, <code>br</code>, <code>h3</code>, <code>a href</code> (https links only).
            <br><br>
            Everything else is stripped, including <code>style</code> and <code>class</code>
            attributes — the client applies its own retro theme, and inline CSS here would distort it.
            Scripts and iframes cannot be saved.
        HTML;
    }
}
