<?php
/**
 * Orchestratore principale del plugin.
 *
 * @package LogicooForm
 */

namespace LogicooForm;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LogicooForm\Entries\SearchIndexer;
use LogicooForm\Activation\SchemaVersion;
use LogicooForm\Admin\Assets;
use LogicooForm\Admin\MenuManager;
use LogicooForm\Admin\MetaBoxes\BuilderMetaBox;
use LogicooForm\Admin\MetaBoxes\EmailNotificationsMetaBox;
use LogicooForm\Admin\MetaBoxes\FormSettingsMetaBox;
use LogicooForm\Admin\MetaBoxes\SubmissionLimitsMetaBox;
use LogicooForm\Admin\Notices;
use LogicooForm\Admin\FormTemplates;
use LogicooForm\Admin\UnregisteredFieldsNotice;
use LogicooForm\Admin\Pages\EntriesPage;
use LogicooForm\Entries\DateRanges;
use LogicooForm\Entries\EntryFileLink;
use LogicooForm\Admin\MetaBoxes\FormCategoryMetaBox;
use LogicooForm\PostType\FormCategoryTaxonomy;
use LogicooForm\Autoclean\AutocleanRunner;
use LogicooForm\Autoclean\AutocleanScheduler;
use LogicooForm\Database\EntryRepository;
use LogicooForm\Database\SaveContinueRepository;
use LogicooForm\Database\ViewsRepository;
use LogicooForm\Email\NotificationMailer;
use LogicooForm\Email\NotificationRepository;
use LogicooForm\Form\FormDeletionCleaner;
use LogicooForm\Form\FormRepository;
use LogicooForm\Form\FormSettingsRepository;
use LogicooForm\Form\LimitRuleRepository;
use LogicooForm\Frontend\Assets as FrontendAssets;
use LogicooForm\Frontend\ShortcodeRenderer;
use LogicooForm\Frontend\SummaryShortcode;
use LogicooForm\ImportExport\FormExporter;
use LogicooForm\Limits\LimitEvaluator;
use LogicooForm\Pdf\PdfGenerator;
use LogicooForm\Places\Availability;
use LogicooForm\Places\Booking;
use LogicooForm\Places\Recount;
use LogicooForm\PostType\FormPostType;
use LogicooForm\Privacy\PrivacyIntegration;
use LogicooForm\SaveContinue\ResumeMailer;
use LogicooForm\SaveContinue\ResumeRateLimiter;
use LogicooForm\SaveContinue\SaveContinueCleaner;
use LogicooForm\SaveContinue\SaveContinueScheduler;
use LogicooForm\Jobs\JobRunner;
use LogicooForm\Jobs\JobsCommand;
use LogicooForm\SaveContinue\SaveProgressHandler;
use LogicooForm\Settings\SettingsRepository;
use LogicooForm\Submission\AjaxSubmissionHandler;
use LogicooForm\Submission\ClassicSubmissionHandler;
use LogicooForm\Submission\FileUploadHandler;
use LogicooForm\Submission\NonceRefreshHandler;
use LogicooForm\Submission\RateLimiter;
use LogicooForm\Submission\RecaptchaVerifier;
use LogicooForm\Submission\SubmissionController;
use LogicooForm\Submission\IdempotencyStore;
use LogicooForm\Validation\ServerValidationPipeline;

/**
 * Singleton avviato su `plugins_loaded` da `logicoo-form.php`. Registra i
 * servizi nel contenitore e collega gli hook WordPress alle classi
 * responsabili — nessun hook è registrato nel costruttore di alcuna
 * classe, per restare testabile (vedi docs/ARCHITECTURE.md §4.1).
 */
final class Plugin {

	/**
	 * Istanza singleton.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Contenitore di servizi del plugin.
	 *
	 * @var Container
	 */
	private Container $container;

	/**
	 * Costruttore privato: usare `instance()`.
	 */
	private function __construct() {
		$this->container = new Container();
		$this->register_services();
	}

	/**
	 * Restituisce l'istanza singleton, creandola alla prima chiamata.
	 *
	 * @return Plugin
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Punto di avvio del plugin, agganciato a `plugins_loaded`.
	 *
	 * @return void
	 */
	public static function boot(): void {
		self::instance()->register_hooks();
	}

	/**
	 * Espone il contenitore di servizi, per le classi che risolvono una
	 * dipendenza condivisa (es. `EntryRepository`).
	 *
	 * @return Container
	 */
	public function container(): Container {
		return $this->container;
	}

	/**
	 * Registra i servizi del plugin.
	 *
	 * @return void
	 */
	private function register_services(): void {
		$this->container->set(
			'entries.repository',
			static function (): EntryRepository {
				return new EntryRepository();
			}
		);

		$this->container->set(
			'views.repository',
			static function (): ViewsRepository {
				return new ViewsRepository();
			}
		);

		$this->container->set(
			'settings.repository',
			static function (): SettingsRepository {
				return new SettingsRepository();
			}
		);

		$this->container->set(
			'form.repository',
			static function (): FormRepository {
				return new FormRepository();
			}
		);

		$this->container->set(
			'email.notification_repository',
			static function (): NotificationRepository {
				return new NotificationRepository();
			}
		);

		$this->container->set(
			'form.settings_repository',
			static function (): FormSettingsRepository {
				return new FormSettingsRepository();
			}
		);

		$this->container->set(
			'submission.rate_limiter',
			static function ( Container $container ): RateLimiter {
				return new RateLimiter( $container->get( 'settings.repository' ) );
			}
		);

		$this->container->set(
			'form.limit_rule_repository',
			static function (): LimitRuleRepository {
				return new LimitRuleRepository();
			}
		);

		$this->container->set(
			'limits.evaluator',
			static function ( Container $container ): LimitEvaluator {
				return new LimitEvaluator( $container->get( 'entries.repository' ) );
			}
		);

		$this->container->set(
			'submission.recaptcha_verifier',
			static function ( Container $container ): RecaptchaVerifier {
				return new RecaptchaVerifier( $container->get( 'settings.repository' ) );
			}
		);

		$this->container->set(
			'submission.file_upload_handler',
			static function (): FileUploadHandler {
				return new FileUploadHandler();
			}
		);

		$this->container->set(
			'submission.validation_pipeline',
			static function (): ServerValidationPipeline {
				return new ServerValidationPipeline();
			}
		);

		$this->container->set(
			'submission.controller',
			static function ( Container $container ): SubmissionController {
				return new SubmissionController(
					$container->get( 'form.repository' ),
					$container->get( 'entries.repository' ),
					$container->get( 'settings.repository' ),
					$container->get( 'submission.rate_limiter' ),
					$container->get( 'submission.validation_pipeline' ),
					$container->get( 'submission.file_upload_handler' ),
					$container->get( 'form.settings_repository' ),
					$container->get( 'submission.recaptcha_verifier' ),
					$container->get( 'form.limit_rule_repository' ),
					$container->get( 'limits.evaluator' ),
					new IdempotencyStore()
				);
			}
		);

		$this->container->set(
			'save_continue.repository',
			static function (): SaveContinueRepository {
				return new SaveContinueRepository();
			}
		);

		$this->container->set(
			'save_continue.rate_limiter',
			static function ( Container $container ): ResumeRateLimiter {
				return new ResumeRateLimiter( $container->get( 'settings.repository' ) );
			}
		);

		$this->container->set(
			'save_continue.mailer',
			static function (): ResumeMailer {
				return new ResumeMailer();
			}
		);
	}

	/**
	 * Collega gli hook WordPress alle classi responsabili.
	 *
	 * @return void
	 */
	private function register_hooks(): void {
		add_action( 'current_screen', array( SchemaVersion::class, 'verify_on_plugin_screen' ) );

		FormPostType::register();
		FormCategoryTaxonomy::register();
		MenuManager::register();
		BuilderMetaBox::register();
		EmailNotificationsMetaBox::register();
		FormSettingsMetaBox::register();
		SubmissionLimitsMetaBox::register();
		FormCategoryMetaBox::register();
		EntriesPage::register();
		EntryFileLink::register();
		Notices::register();
		UnregisteredFieldsNotice::register();
		FormTemplates::register();
		Assets::register();
		FormExporter::register();

		ShortcodeRenderer::register();
		SummaryShortcode::register();
		FrontendAssets::register();

		AjaxSubmissionHandler::register();
		NonceRefreshHandler::register();
		ClassicSubmissionHandler::register();
		SaveProgressHandler::register();

		// Priorità 1: le date ISO degli intervalli (BK-008) sono salvate prima di PDF e notifiche.
		DateRanges::register();
		// BK-026: posti rilasciati a ogni eliminazione di risposte.
		Booking::register();
		// BK-009/BK-024: disponibilità dei posti per la pagina.
		Availability::register();
		// BK-028: riallineamento giornaliero dei contatori dei posti.
		Recount::register();
		// BK-027: scadenza delle risposte in attesa (coda dei lavori del core).
		\LogicooForm\Entries\PendingExpiry::register();

		// Priorità 5, esplicitamente prima di `NotificationMailer` (priorità 10 di default): una
		// notifica che allega il PDF (PD-007) deve trovarlo già generato — vedi il docblock di classe.
		PdfGenerator::register();
		NotificationMailer::register();
		\LogicooForm\I18n\EntryLocale::register();
		\LogicooForm\I18n\StringRegistry::register();
		\LogicooForm\Calendar\IcsLink::register();

		PrivacyIntegration::register();
		FormDeletionCleaner::register();

		AutocleanRunner::register();
		SaveContinueCleaner::register();
		AutocleanScheduler::register();
		SaveContinueScheduler::register();

		// QC-015 — coda comune dei lavori degli addon.
		JobRunner::register();
		SearchIndexer::register();
		JobsCommand::register();
	}
}
