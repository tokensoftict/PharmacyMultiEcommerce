<?php

use Illuminate\Support\Facades\Schedule;

//Schedule::command("app:send-push-notification-to-clients-phone")->everyMinute()->withoutOverlapping();
//Schedule::command("app:import-order-from-old-server")->everyTwoMinutes()->withoutOverlapping();
Schedule::command("app:rec-calculate-door-step-delivery")->everyMinute()->withoutOverlapping();

// Keep only 3 weeks of push notification data
Schedule::command("push-notifications:prune --days=21")->dailyAt('02:00')->withoutOverlapping();

// Campaign: Check for abandoned carts every 15 minutes
Schedule::command("campaigns:check-cart-abandonment")->everyFifteenMinutes()->withoutOverlapping();

// OPay TN Transactions: daily reconciliation (midnight cut-over & end-of-day catch-up)
Schedule::command("opay:reconcile-tn-transactions --days=2")->dailyAt('00:10')->withoutOverlapping();
Schedule::command("opay:reconcile-tn-transactions --days=1")->dailyAt('23:50')->withoutOverlapping();

// Reconcile stocks missing images in mystore by requesting PSGDC to re-upload & sync them
Schedule::command("stock:reconcile-images")->everyFifteenMinutes()->withoutOverlapping();

