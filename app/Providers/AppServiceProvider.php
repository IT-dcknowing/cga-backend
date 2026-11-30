<?php

namespace App\Providers;

use App\Domain\Announcements\Models\Announcement;
use App\Domain\Announcements\Policies\AnnouncementPolicy;
use App\Domain\Audit\AuditLogger;
use App\Domain\Auth\Support\AuthSession;
use App\Domain\Auth\Support\InvitationToken;
use App\Domain\Banking\Models\Bank;
use App\Domain\Banking\Models\BankingConsent;
use App\Domain\Banking\Policies\BankingPolicy;
use App\Domain\Closing\Models\ClosingCampaign;
use App\Domain\Closing\Policies\ClosingCampaignPolicy;
use App\Domain\Concerns\Models\Concern;
use App\Domain\Concerns\Policies\ConcernPolicy;
use App\Domain\Documents\Listeners\CancelCertificatesOnRadiation;
use App\Domain\Documents\Listeners\ProduceRadiationNoticeOnValidation;
use App\Domain\Documents\Listeners\ProduceReceiptOnConfirmation;
use App\Domain\Documents\Models\AttestationBlock;
use App\Domain\Documents\Models\DocumentTemplate;
use App\Domain\Documents\Models\GeneratedDocument;
use App\Domain\Documents\Policies\AttestationBlockPolicy;
use App\Domain\Documents\Policies\DocumentPolicy;
use App\Domain\Documents\Policies\DocumentTemplatePolicy;
use App\Domain\Dues\Models\NetworkDue;
use App\Domain\Dues\Policies\NetworkDuePolicy;
use App\Domain\Exports\Models\Export;
use App\Domain\Exports\Policies\ExportPolicy;
use App\Domain\Imports\Models\ImportBatch;
use App\Domain\Imports\Policies\ImportBatchPolicy;
use App\Domain\Members\Events\RadiationCancelled;
use App\Domain\Members\Events\RadiationValidated;
use App\Domain\Members\Models\BusinessReferrer;
use App\Domain\Members\Models\Member;
use App\Domain\Members\Policies\MemberPolicy;
use App\Domain\Members\Policies\ReferrerPolicy;
use App\Domain\Notifications\Channels\SmsChannel;
use App\Domain\Notifications\Channels\WhatsappChannel;
use App\Domain\Notifications\Contracts\SmsProvider;
use App\Domain\Notifications\Contracts\WhatsappProvider;
use App\Domain\Notifications\Listeners\LogNotificationActivity;
use App\Domain\Notifications\Listeners\NotifyDomainEvents;
use App\Domain\Notifications\Mail\PlatformMailTransport;
use App\Domain\Notifications\Models\MessageCampaign;
use App\Domain\Notifications\Models\MessagingProvider;
use App\Domain\Notifications\Policies\MessageCampaignPolicy;
use App\Domain\Notifications\Policies\MessagingProviderPolicy;
use App\Domain\Notifications\Policies\NotificationPolicy;
use App\Domain\Notifications\Providers\ConfiguredSmsProvider;
use App\Domain\Notifications\Providers\ConfiguredWhatsappProvider;
use App\Domain\Notifications\Support\MessagingProviders;
use App\Domain\Obligations\Models\CenterObligation;
use App\Domain\Obligations\Models\MemberObligation;
use App\Domain\Obligations\Models\ObligationType;
use App\Domain\Obligations\Policies\CenterObligationPolicy;
use App\Domain\Obligations\Policies\MemberObligationPolicy;
use App\Domain\Obligations\Policies\ObligationTypePolicy;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Organizations\Policies\OrganizationPolicy;
use App\Domain\Payments\Events\PaymentConfirmed;
use App\Domain\Payments\Models\Invoice;
use App\Domain\Payments\Models\InvoicingProvider;
use App\Domain\Payments\Models\MemberPayment;
use App\Domain\Payments\Policies\InvoicePolicy;
use App\Domain\Payments\Policies\InvoicingProviderPolicy;
use App\Domain\Payments\Policies\PaymentPolicy;
use App\Domain\Platform\Models\FailedJob;
use App\Domain\Platform\Models\Setting;
use App\Domain\Platform\Policies\FailedJobPolicy;
use App\Domain\Platform\Policies\SettingPolicy;
use App\Domain\Referentials\Models\Commune;
use App\Domain\Referentials\Models\Holiday;
use App\Domain\Referentials\Models\NationalReference;
use App\Domain\Referentials\Models\RegionalDirectorate;
use App\Domain\Referentials\Models\Sector;
use App\Domain\Referentials\Models\TaxOffice;
use App\Domain\Referentials\Policies\ReferenceDataPolicy;
use App\Domain\Referentials\Policies\ReferentialPolicy;
use App\Domain\Referentials\ReferenceData\ReferenceDataset;
use App\Domain\Reports\Models\CgaPerson;
use App\Domain\Reports\Models\CgaResource;
use App\Domain\Reports\Models\QuarterlyReport;
use App\Domain\Reports\Policies\PermanentProfilePolicy;
use App\Domain\Reports\Policies\QuarterlyReportPolicy;
use App\Domain\Statistics\Models\StatOrgDaily;
use App\Domain\Statistics\Policies\StatisticsPolicy;
use App\Domain\Statistics\Support\StatsRefresh;
use App\Domain\Trainings\Models\Training;
use App\Domain\Trainings\Models\TrainingRegistration;
use App\Domain\Trainings\Policies\TrainingPolicy;
use App\Domain\Users\Http\Controllers\UserPermissionController;
use App\Domain\Users\Models\RolePermission;
use App\Domain\Users\Models\User;
use App\Domain\Users\Permissions\PermissionCatalog;
use App\Domain\Users\Permissions\PermissionResolver;
use App\Domain\Users\Policies\AgentPolicy;
use App\Domain\Users\Policies\RolePermissionPolicy;
use App\Domain\Users\Support\AgentDirectory;
use App\Support\Calendar\BusinessCalendar;
use App\Support\Config\SettingsService;
use App\Support\Files\LibreOfficePdfConverter;
use App\Support\Files\PdfConverter;
use App\Support\Logging\ActivityLogger;
use App\Support\Logging\RequestContext;
use App\Support\Logging\SystemActivityListener;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenantContext;
use App\Support\Validation\Rules\NotCommonPassword;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\DevCommands;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Services du socle (06-IMPLEMENTATION-PLAN étapes 0.7 et 0.7b). Ceux qui dépendent de la requête
     * ou de l'espace actif sont « scoped » : une instance par requête et par Job.
     */
    public function register(): void
    {
        $this->app->singleton(PermissionCatalog::class);
        $this->app->singleton(PermissionResolver::class);
        $this->app->singleton(SystemActivityListener::class);

        $this->app->scoped(RequestContext::class);
        $this->app->scoped(TenantContext::class);
        $this->app->scoped(Tenancy::class);
        $this->app->scoped(AuditLogger::class);
        $this->app->scoped(ActivityLogger::class);
        $this->app->scoped(SettingsService::class);
        $this->app->scoped(BusinessCalendar::class);
        $this->app->scoped(AuthSession::class);

        // Pilote SMS « log » jusqu'au branchement des fournisseurs de l'écran « Envois » (lot 6).
        // Envois par le compte actif de l'écran « Envois » (RG-NOT-05), journal sans compte actif.
        $this->app->bind(SmsProvider::class, ConfiguredSmsProvider::class);
        $this->app->bind(WhatsappProvider::class, ConfiguredWhatsappProvider::class);

        // Conversion PDF : pilote choisi par PDF_CONVERTER (02-TRD §8.2).
        $this->app->bind(PdfConverter::class, static fn (Application $app): PdfConverter => match (config('pdf.driver')) {
            'libreoffice' => $app->make(LibreOfficePdfConverter::class),
            default => throw new InvalidArgumentException('Pilote de conversion PDF inconnu : '.var_export(config('pdf.driver'), true)),
        });
    }

    public function boot(): void
    {
        // Somme des poids d'un paramètre (bancabilité, RG-BNK-03) : « weights_total:100 » sur une liste de nombres
        // ou d'objets portant un poids (weight).
        Validator::extend('weights_total', static function (string $attribute, mixed $value, array $parameters): bool {
            if (! is_array($value) || $value === []) {
                return false;
            }
            $total = 0;
            foreach ($value as $item) {
                $weight = is_array($item) ? ($item['weight'] ?? null) : $item;
                if (! is_int($weight)) {
                    return false;
                }
                $total += $weight;
            }

            return $total === (int) ($parameters[0] ?? 100);
        });
        Validator::replacer('weights_total', static fn (string $message, string $attribute, string $rule, array $parameters): string => str_replace(':total', (string) ($parameters[0] ?? 100), $message));

        // Jobs, tâches planifiées et commandes au journal d'activité (02-TRD §6.5).
        Event::subscribe(SystemActivityListener::class);
        Event::subscribe(LogNotificationActivity::class);
        // Notifications des événements des modules (PRD M13) : écouteur résolu à l'événement, pas au démarrage.
        foreach (NotifyDomainEvents::LISTENS as $event => $method) {
            Event::listen($event, [NotifyDomainEvents::class, $method]);
        }

        // Documents produits ou annulés par les événements d'autres modules (F-DOC-01, RG-DOC-08).
        Event::listen(PaymentConfirmed::class, ProduceReceiptOnConfirmation::class);
        Event::listen(RadiationValidated::class, CancelCertificatesOnRadiation::class);
        Event::listen(RadiationValidated::class, ProduceRadiationNoticeOnValidation::class);
        // Recalcul ciblé des statistiques du CGA (02-TRD §9).
        foreach ([PaymentConfirmed::class, RadiationValidated::class, RadiationCancelled::class] as $statsEvent) {
            Event::listen($statsEvent, [StatsRefresh::class, 'handle']);
        }

        // Canal « sms » des notifications (02-TRD §10).
        Notification::extend('sms', static fn (Application $app): SmsChannel => $app->make(SmsChannel::class));
        Notification::extend('whatsapp', static fn (Application $app): WhatsappChannel => $app->make(WhatsappChannel::class));
        Mail::extend('platform', static fn (array $config): PlatformMailTransport => new PlatformMailTransport(
            app(MessagingProviders::class), app('mail.manager'), (string) ($config['fallback'] ?? 'log'),
        ));

        // Mot de passe : longueur minimale et refus des mots de passe courants (02-TRD §6.1).
        Password::defaults(static fn (): Password => Password::min((int) config('auth.password_min_length'))->rules([new NotCommonPassword]));

        // Référentiels nationaux : une même politique (lecture pour tous, gestion referentials.manage).
        foreach ([RegionalDirectorate::class, TaxOffice::class, Commune::class, Sector::class, Holiday::class, NationalReference::class] as $referential) {
            Gate::policy($referential, ReferentialPolicy::class);
        }

        // Données de référence remplaçables par fichier (RG-DATA-01, 02).
        Gate::policy(ReferenceDataset::class, ReferenceDataPolicy::class);

        // Registre des CGA et fiche du CGA de l'espace actif (PRD §3.3).
        Gate::policy(Organization::class, OrganizationPolicy::class);

        // Bancabilité (PRD M18) : une politique pour le module, demandée par la classe du consentement.
        Gate::policy(BankingConsent::class, BankingPolicy::class);
        Gate::policy(Bank::class, BankingPolicy::class);

        // Dossiers des adhérents (M04).
        Gate::policy(Member::class, MemberPolicy::class);
        Gate::policy(BusinessReferrer::class, ReferrerPolicy::class);
        Gate::policy(MemberPayment::class, PaymentPolicy::class);
        Gate::policy(Invoice::class, InvoicePolicy::class);
        Gate::policy(InvoicingProvider::class, InvoicingProviderPolicy::class);

        // Obligations fiscales et sociales (M07).
        Gate::policy(ObligationType::class, ObligationTypePolicy::class);
        Gate::policy(MemberObligation::class, MemberObligationPolicy::class);
        Gate::policy(CenterObligation::class, CenterObligationPolicy::class);
        Gate::policy(ClosingCampaign::class, ClosingCampaignPolicy::class);

        // Rapport trimestriel (M09) : fiche permanente du CGA.
        Gate::policy(CgaPerson::class, PermanentProfilePolicy::class);
        Gate::policy(CgaResource::class, PermanentProfilePolicy::class);
        Gate::policy(QuarterlyReport::class, QuarterlyReportPolicy::class);

        // Notifications dans la plateforme (PRD M13) : celles de l'utilisateur, dans son espace actif.
        Gate::policy(DatabaseNotification::class, NotificationPolicy::class);
        Gate::policy(MessagingProvider::class, MessagingProviderPolicy::class);
        Gate::policy(MessageCampaign::class, MessageCampaignPolicy::class);

        // Paramètres du réseau et de la plateforme (02-TRD §7.5).
        Gate::policy(Setting::class, SettingPolicy::class);
        // Files d'attente et travaux en échec (02-TRD §12.3).
        Gate::policy(FailedJob::class, FailedJobPolicy::class);

        // Préoccupations (PRD M10).
        Gate::policy(Concern::class, ConcernPolicy::class);

        // Tableaux de bord et statistiques (PRD M15).
        Gate::policy(StatOrgDaily::class, StatisticsPolicy::class);

        // Annonces (PRD M12).
        Gate::policy(Announcement::class, AnnouncementPolicy::class);
        Gate::policy(Export::class, ExportPolicy::class);

        // Formations (PRD M11).
        Gate::policy(Training::class, TrainingPolicy::class);
        Gate::policy(TrainingRegistration::class, TrainingPolicy::class);

        // Cotisation CNCGA (PRD M14).
        Gate::policy(NetworkDue::class, NetworkDuePolicy::class);

        // Documents officiels produits ou déposés (M08).
        Gate::policy(GeneratedDocument::class, DocumentPolicy::class);
        Gate::policy(AttestationBlock::class, AttestationBlockPolicy::class);
        Gate::policy(DocumentTemplate::class, DocumentTemplatePolicy::class);

        // Imports de fichiers Excel (M17).
        Gate::policy(ImportBatch::class, ImportBatchPolicy::class);

        // Agents d'une organisation (F-ORG-09, F-ORG-10) : un compte n'est trouvé que s'il est agent de
        // l'organisation de l'espace actif (chargé avant la liaison, ResolveTenant).
        Gate::policy(User::class, AgentPolicy::class);

        // Droits par rôle (F-ADM-05).
        Gate::policy(RolePermission::class, RolePermissionPolicy::class);
        // Sous /platform, l'administrateur vise les utilisateurs du CNCGA (RG-ROLE-07).
        Route::bind('agent', static fn (string $id, RouteDefinition $route): User => app(AgentDirectory::class)->find(
            str_starts_with((string) $route->getName(), 'platform.') ? UserPermissionController::network() : app(TenantContext::class)->organization(),
            $id,
        ));

        // Développement (php artisan dev) : un seul processus écoute les files des workers de production
        // (infra/supervisor : default, documents, notifications, imports).
        DevCommands::artisan('queue:listen --queue=default,documents,notifications,imports --tries=1 --timeout=0', 'queue');

        // Lien d'invitation : l'invitation est désignée par son jeton secret (F-AUTH-02).
        Route::bind('invitationToken', static fn (string $token): InvitationToken => InvitationToken::resolve($token));
    }
}
