<?php

use App\Http\Controllers\ChatgptSmbController;
use Illuminate\Support\Facades\Route;

/*
 * The ChatGPT-Enterprise-SMB section (Geekspeaker fork): its lead board, its signup links
 * and their CSV, and the link actions on a section lead. ACL keys: chatgpt_smb.*.
 */
Route::controller(ChatgptSmbController::class)->prefix('chatgpt-smb')->group(function () {
    Route::get('leads', 'leads')->name('admin.chatgpt_smb.leads');

    Route::get('links', 'index')->name('admin.chatgpt_smb.links.index');

    Route::get('links/export', 'export')->name('admin.chatgpt_smb.links.export');

    Route::post('leads/{id}/give-link', 'give')->whereNumber('id')->name('admin.chatgpt_smb.links.give');

    Route::post('links/{id}/redeem', 'redeem')->whereNumber('id')->name('admin.chatgpt_smb.links.redeem');

    Route::post('links/{id}/release', 'release')->whereNumber('id')->name('admin.chatgpt_smb.links.release');
});
