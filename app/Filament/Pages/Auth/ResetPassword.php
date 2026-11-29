<?php

namespace App\Filament\Pages\Auth;

use Filament\Auth\Http\Responses\Contracts\PasswordResetResponse;
use Filament\Auth\Pages\PasswordReset\ResetPassword as BaseResetPassword;
use Filament\Schemas\Components\Component;

/** "Choose a new password" from the e-mailed link. AUTH-ADMIN-001: the typed passwords are not sent back to the browser. */
class ResetPassword extends BaseResetPassword
{
    public function resetPassword(): ?PasswordResetResponse
    {
        try {
            // Checked first: a weak or mismatched password shows its error and costs no try. Filament counts every
            // press (two a minute), so two typing mistakes used to lock the page for a minute (PRV1-15).
            $this->form->validate();

            return parent::resetPassword();
        } finally {
            $this->password = null;
            $this->passwordConfirmation = null;
        }
    }

    /** The rules of a password are written under the field, not discovered by trial and error. */
    protected function getPasswordFormComponent(): Component
    {
        $field = parent::getPasswordFormComponent();

        return method_exists($field, 'helperText') ? $field->helperText(__('provider.register.password_hint')) : $field;
    }
}
