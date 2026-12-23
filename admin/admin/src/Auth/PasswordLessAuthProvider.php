<?php

namespace Simp\Pindrop\Modules\admin\src\Auth;

use InvalidArgumentException;
use Override;
use Simp\Multiform\lib\field\Button;
use Simp\Multiform\lib\field\Email;
use Simp\Multiform\lib\form\Form;
use Simp\Multiform\lib\form\FormState;
use Simp\Pindrop\Auth\AuthProviderInterface;
use Simp\Pindrop\Entity\User\User;
use Simp\Pindrop\Entity\User\UserVerification;
use Simp\Pindrop\Mail\MailManager;
use Simp\Pindrop\Routing\Url;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class PasswordLessAuthProvider implements AuthProviderInterface
{
    #[Override]
    public function id()
    {
        return "admin.auth.passwordless";
    }

    #[Override]
    public function label()
    {
        return "Login by email without password";
    }

    #[Override]
    public function form(Request $request, FormState $formState): Form|Response|RedirectResponse|array
    {
        $email = new Email();
        $email->setName('email');
        $email->setPlaceholder('enter your email address');
        $email->setLabel("Email address");
        $email->setHtmlId("email");
        $email->setHtmlClass(["admin-form-control"]);
        $email->setAutocomplete(true);
        $email->setValue($request->request->get('email'));

        $submit = new Button();
        $submit->setType('submit');
        $submit->setValue('Sign In');
        $submit->setHtmlClass(['admin-button admin-button-primary admin-button-full']);

        $form = new Form();
        $form->addField($email, 'email');
        $form->addField($submit, 'submit');
        $form->setAction(Url::routeByName('user.login'));
        $form->setMethod('POST');
        $form->setAttribute('class', 'auth-form');

        if ($request->isMethod(Request::METHOD_POST)) {
            $email = $formState->getValue('email');

            // Validate required fields
            if (empty($email)) {
                throw new InvalidArgumentException("Email is required");
            }

            // Find user by email
            $user = User::loadByEmail($email, getAppContainer()->get('database'));
            if ($user) {
                return self::sendLoginEmail($user, $request);
            }

        }

        return $form;
    }

    public function customFormBuild(FormState $formState): ?callable
    {
        return static function ($field) use ($formState) {
            $field_html = NormalAuthentication::markUpBuild($field, $formState);
            if ($field->getType() === 'checkbox') {
                return (string) '<div class="admin-form-check">' . $field_html . '</div>';
            }
            return (string) '<div class="admin-form-group">' . $field_html . '</div>';
        };
    }

    public static function sendLoginEmail(User $user, Request $request)
    {
        $token = UserVerification::createEmailVerificationToken(
            getAppContainer()->get('database'),
            getAppContainer()->get('logger'),
            $user->getId(),
            $user->getEmail(),
            $request->getClientIp(),
            $request->getUserInfo()
        );

        $loginUrl = Url::routeByName(
            'AdminAttributeRouteController.loginViaEmail',
            ['token' => $token->getToken()],
            true
        );

        $subject = "One-Time Login Request";

        $username = htmlspecialchars($user->getUsername(), ENT_QUOTES, 'UTF-8');

        $message = "<p>Hello {$username},</p>";
        $message .= "<p>You have requested to log in to your account. Please click the link below to complete your login:</p>";
        $message .= "<p><a href=\"{$loginUrl}\">Login to your account</a></p>";
        $message .= "<p>If you did not request this action, please ignore this email.</p>";
        $message .= "<p>For security reasons, this login link should only be used by you.</p>";

        $message1 = "Hello " . $user->getUsername() . ",\n\n";
        $message1 .= "You have requested to log in to your account. Please use the link below to complete your login:\n\n";
        $message1 .= $loginUrl . "\n\n";
        $message1 .= "If you did not request this action, please ignore this email.\n\n";
        $message1 .= "For security reasons, this login link should only be used by you.";
        /**
         * @var MailManager
         */
        $mail = getAppContainer()->get('mail.manager');
        $mail->sendHtml($user->getEmail(), $subject, $message, $message1);
        
        $redirect = Url::routeByName("user.login", ['message'=>"Login email sent to your email!"]);
        $redirect = new RedirectResponse($redirect);
        return $redirect;
    }
}
