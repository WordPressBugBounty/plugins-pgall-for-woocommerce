<?php

declare( strict_types=1 );

namespace CodeMShop\PAFW\Subscription;

use CodeMShop\PAFW\Subscription\Database\Installer;
use CodeMShop\PAFW\Subscription\Integration\Checkout;
use CodeMShop\PAFW\Subscription\Integration\AdminPage;
use CodeMShop\PAFW\Subscription\Integration\MailListener;
use CodeMShop\PAFW\Subscription\Integration\MyAccount;
use CodeMShop\PAFW\Subscription\Integration\OrderListener;
use CodeMShop\PAFW\Subscription\Integration\PaymentMethodListener;
use CodeMShop\PAFW\Subscription\Integration\ProductGuard;
use CodeMShop\PAFW\Subscription\Integration\ProductMeta;
use CodeMShop\PAFW\Subscription\Integration\RenewalListener;
use CodeMShop\PAFW\Subscription\Rest\AdminController;
use CodeMShop\PAFW\Subscription\Rest\StatsController;
use CodeMShop\PAFW\Subscription\Services\BulkAmountRunner;
use CodeMShop\PAFW\Subscription\Services\PreRenewalNoticeScheduler;
use CodeMShop\PAFW\Subscription\Services\RenewalScheduleSync;
use CodeMShop\PAFW\Subscription\Services\RenewalScheduler;
use CodeMShop\PAFW\Subscription\Services\StatsScheduler;

defined( 'ABSPATH' ) || exit;
final class Plugin {
	private static bool $booted = false;
	public static function init(): void {
		if ( self::$booted ) {
			return;
		}

		self::$booted = true;

		add_action(
			'init',
			static function (): void {
				Installer::maybe_install();
			},
			1
		);

		ProductMeta::register();
		ProductGuard::register();
		Checkout::register();
		OrderListener::register();
		RenewalListener::register();
		PaymentMethodListener::register();
		MyAccount::register();
		MailListener::register();
		AdminController::register();
		StatsController::register();
		AdminPage::register();
		RenewalScheduleSync::register();
		PreRenewalNoticeScheduler::register();
		RenewalScheduler::register();
		StatsScheduler::register();
		BulkAmountRunner::register();
	}
}
