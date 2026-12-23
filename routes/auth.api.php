<?php

use App\Http\Middleware\DetectApplicationEnvironment;
use Illuminate\Support\Facades\Route;

Route::prefix("account")->namespace("Account")->group(function(){
    Route::post("/login", ["as" => "account.login", "uses" => "LoginController"])->middleware('throttle:auth');
    Route::post("/login_without_password", ["as" => "account.login", "uses" => "RequestForAuthCodeController"])->middleware('throttle:otp');
    Route::post("/complete_login", ["as" => "account.login", "uses" => "CompleteLoginWithOutPasswordController"])->middleware('throttle:auth');
    Route::post("/signup", ['as' => 'account.signup', 'uses' => "SignupController"])->middleware('throttle:otp');
    Route::post("/forgot-password", ['as' => 'account.forgot-password', 'uses' => "ForgotPasswordController"])->middleware('throttle:otp');
    Route::post("/reset-password", ['as' => 'account.reset-password', 'uses' => "ResetPasswordController"])->middleware('throttle:auth');
    Route::post("/verify-phone", ['as' => 'account.verify-phone', 'uses' => "PhoneNumberVerificationController"])->middleware(['auth:sanctum', 'throttle:auth']);
    Route::post("/verify-email", ['as' => 'account.verify-email', 'uses' => "EmailAddressVerificationController"])->middleware(['auth:sanctum', 'throttle:auth']);
    Route::post("/resend-verification", ['as' => 'account.resend-verification', 'uses' => "ResendVerificationController"])->middleware(['auth:sanctum', 'throttle:otp']);
    Route::get("/my-qrcode", ["as" => "account.my-qrcode", "uses" => "QRCodeController"]);
    Route::get("/logout", ["as" => "account.logout", "uses" => "LogoutController"])->middleware(['auth:sanctum']);
    Route::get("/me", ["as" => "account.me", "uses" => "MeController"])->middleware(['auth:sanctum']);
    Route::post("/update", ["as" => "account.update", "uses" => "UpdateAccountController"])->middleware(['auth:sanctum']);
    Route::post("/update-customer-type", ["as" => "account.update-customer-type", "uses" => "UpdateCustomerTypeController"])->middleware(['auth:sanctum']);
    Route::get("delete-my-account", ["as" => "account.delete-my-account", "uses" => "DeleteMyAccountController"])->middleware('throttle:auth');
    Route::get("restore-my-account", ["as" => "account.restore-my-account", "uses" => "RestoreMyAccountController"])->middleware('throttle:auth');
    Route::get("frontend-apps", ["as" => "account.frontend-apps", "uses" => "FrontEndAppsController"]);

    Route::middleware(['auth:sanctum'])->group(function(){
        Route::post("/change-password", ["as" => "account.change-password", "uses" => "ChangePasswordController"]);

        // ── Referral System ───────────────────────────────────────────────────────
        Route::get("/referral-code", [
            "as"   => "account.referral-code",
            "uses" => "ReferralController@referralCode",
        ]);
        Route::get("/referrals/me", [
            "as"   => "account.referrals.me",
            "uses" => "ReferralController@myReferrals",
        ]);
    });
});


