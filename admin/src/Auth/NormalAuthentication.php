<?php

namespace Simp\Pindrop\Modules\admin\src\Auth;

use DateInterval;
use DateTime;
use Exception;
use InvalidArgumentException;
use RuntimeException;
use Simp\Multiform\lib\field\Button;
use Simp\Multiform\lib\field\Checkbox;
use Simp\Multiform\lib\field\Email;
use Simp\Multiform\lib\field\FieldBase;
use Simp\Multiform\lib\field\Password;
use Simp\Multiform\lib\form\Form;
use Simp\Multiform\lib\form\FormState;
use Simp\Multiform\lib\Helper;
use Simp\Pindrop\Auth\AuthProviderInterface;
use Simp\Pindrop\Entity\User\CurrentUser;
use Simp\Pindrop\Entity\User\User;
use Simp\Pindrop\Events\SystemEvents\Events;
use Simp\Pindrop\FactorAuthentication\TwoFactorManager;
use Simp\Pindrop\Modules\admin\src\Plugin\AdminSettings;
use Simp\Pindrop\Modules\admin\src\Plugin\TwoFactorSettings;
use Simp\Pindrop\Routing\Url;
use Simp\Pindrop\Session\SessionStorage;
use Simp\Pindrop\Settings\Settings;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class NormalAuthentication implements AuthProviderInterface
{
    public function id()
    {
        return "admin.normal.auth";
    }

    public function label()
    {
        return "Email address and password authentication";
    }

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
        
        $password = new Password();
        $password->setName('password');
        $password->setHtmlId('password');
        $password->setHtmlClass(['admin-form-control']);
        $password->setPlaceholder('enter your password');
        $password->setValue($request->request->get('password'));
        $password->setLabel("Password");

        $remember = new Checkbox();
        $remember->setName('remember');
        $remember->setHtmlId('remember');
        $remember->setHtmlClass(['admin-form-check-input']);
        $remember->setLabel('Remember me for 24 hours');

        $submit = new Button();
        $submit->setType('submit');
        $submit->setValue('Sign In');
        $submit->setHtmlClass(['admin-button admin-button-primary admin-button-full']);


        $form = new Form();
        $form->addField($email, 'email');
        $form->addField($password, 'password');
        $form->addField($remember, 'remember');
        $form->addField($submit, 'submit');
        $form->setAction(Url::routeByName('user.login'));
        $form->setMethod('POST');
        $form->setAttribute('class', 'auth-form');

         if ($request->isMethod('POST')) {
            $data = $formState->getValues();
            $sessionCreationAttempted = false;

            try {
                // Validate required fields
                if (empty($data['email']) || empty($data['password'])) {
                    throw new InvalidArgumentException("Email and password are required");
                }

                // Find user by email
                $user = User::loadByEmail($data['email'], getAppContainer()->get('database'));
                if (!$user) {
                    throw new InvalidArgumentException("Invalid credentials");
                }

                // Verify password
                if (!$user->verifyPassword($data['password'])) {
                    throw new InvalidArgumentException("Invalid credentials");
                }

                // Check user status
                if ($user->getStatus() === User::STATUS_BANNED) {
                    throw new InvalidArgumentException("Account banned");
                }

                if ($user->getStatus() === User::STATUS_SUSPENDED) {
                    throw new InvalidArgumentException("Account suspended");
                }

                $settings = new Settings(getAppContainer()->get('database'));
                $twoFactor = $settings->getSetting(new TwoFactorSettings()->settingKey());

                if ($twoFactor && $twoFactor->get('is_enabled') == 1) {
                    appEvents()->invokeEvents(Events::TWO_FACTOR_AUTHENTICATION_REQUIRED, [
                        "user" => $user,
                    ]);

                    $provider = $twoFactor->get('two_factor_key');
                    if ($provider) {
                        $providerManager = new TwoFactorManager(getAppContainer()->get('plugin.manager'));
                        $provider = $providerManager->getTwofactorAuthenticationProvider($provider);

                        if (!empty($provider)) {
                            SessionStorage::add('two_factor_session', [
                                'provider' => $provider?->key(),
                                'user' => $user->getId(),
                            ]);

                            return new RedirectResponse($provider?->redirectLink());
                        }
                    }
                }

                // Create session
                $sessionId = session_id();
                $session = new CurrentUser(getAppContainer()->get('database'), getAppContainer()->get('logger'));
                $session->setUserId($user->getId());
                $session->setSessionId($sessionId);
                $session->setIpAddress($request->getClientIp());
                $session->setUserAgent($request->headers->get('User-Agent'));
                $session->setExpiresAt(new DateTime()->add(new DateInterval('PT24H')));
                $session->setUser($user);
                $session->setUserData($user->toArray());

                $sessionCreationAttempted = true;
                if ($session->create()) {
                    // Set session cookie
                    $settings = new Settings(getAppContainer()->get('database'));
                    $settingsAdmin = $settings->getSetting(new AdminSettings()->settingKey());

                    $url = Url::routeByName('users.view.user', ['user_id' => $user->getId()]);

                    if ($settingsAdmin?->get('login_redirect')) {
                        $url = $settingsAdmin->get('login_redirect');
                        $url = substr($url, 0, strrpos($url, '('));
                        $url = trim($url);
                    }

                    $response = new RedirectResponse(!empty($url) ? $url : '/');
                    $response->headers->setCookie(
                        new Cookie(
                            'session_id',
                            $sessionId,
                            new DateTime('+24 hours'),
                            '/',
                            null,
                            true,
                            true,
                        )
                    );
                    getAppContainer()->get('logger')->info('User logged in successfully', [
                        'user_id' => $user->getId(),
                        'email' => $user->getEmail(),
                        'ip' => $request->getClientIp()
                    ]);

                    return $response;
                } else {
                    throw new RuntimeException("Failed to create session");
                }

            } catch (Exception $e) {
                if (!$sessionCreationAttempted) {
                    appEvents()->invokeEvents(Events::AUTH_LOGIN_FAILED, [
                        'email' => $data['email'] ?? null
                    ]);
                }
                getAppContainer()->get('logger')->error('Login failed', [
                    'error' => $e->getMessage(),
                    'email' => $data['email'] ?? 'unknown',
                    'ip' => $request->getClientIp()
                ]);

                return [
                    'page_title' => 'Login',
                    'error' => $e->getMessage(),
                    'old_input' => $data,
                    '_form' => $form
                ];
            }
        }


        return $form;
    }

    public function customFormBuild(FormState $formState): ?callable
    {
        return static function($field) use ($formState) {
            $field_html = NormalAuthentication::markUpBuild($field, $formState);
            if ($field->getType() === 'checkbox') {
                return (string) '<div class="admin-form-check">'. $field_html . '</div>';
            }
            return (string) '<div class="admin-form-group">'. $field_html . '</div>';
        };
    }

    public static function markUpBuild(FieldBase $field, FormState $formState) {
        $element = $field->getElement();
        $attributes = Helper::fieldAttributes($field);
        $name = $field->getName();
        if ($field->getHtmlId() === '' && in_array($element, ['input', 'textarea', 'select'], true)) {
            $attributes['id'] = $name;
        }
        $submitData = $formState->getValues();

        $value = array_key_exists($name, $submitData)
            ? $submitData[$name]
            : ($field->getValue() !== null ? $field->getValue() : $field->getDefault());

        if ($element === 'input') {
            $attributes['type'] = $field->getType();
            $attributes['name'] = $name;
            if ($field->getType() === 'file') {
                unset($attributes['value']);
            } else {
                $attributes['value'] = $value;
            }
            $attributes['placeholder'] = $field->getPlaceholder();
            $attributes['required'] = $field->isRequired();
            $attributes['disabled'] = $field->isDisabled();
            $attributes['readonly'] = $field->isReadonly();
            $attributes['autofocus'] = $field->getAutofocus();
            $attributes['autocomplete'] = $field->getAutocomplete() ? 'on' : 'off';
            $attributes['multiple'] = $field->getMultiple();
            $attributes['size'] = $field->getSize() ?: null;
            $attributes['maxlength'] = $field->getMaxlength() ?: null;
            $attributes['minlength'] = $field->getMinlengthHeight() ?: null;
            $attributes['step'] = $field->getSteps() ?: null;
            $attributes['pattern'] = $field->getPattern();
            if ($field->getList() && !array_key_exists('list', $attributes)) {
                $attributes['list'] = implode(' ', $field->getList());
            }

            if ($field->getType() === 'checkbox') {
                return '<input' . Helper::renderAttributes($attributes) . ' />' .
                self::renderLabel($field);
            }
            return self::renderLabel($field)
                . '<input' . Helper::renderAttributes($attributes) . ' />';
        }
    }

    /**
     * Renders a label associated with a field when it has a label.
     *
     * @param FieldBase $field The field.
     *
     * @return string The label markup, or an empty string.
     */
    public static function renderLabel(FieldBase $field): string
    {
        if ($field->getLabel() === '') {
            return '';
        }

        $id = $field->getHtmlId() !== '' ? $field->getHtmlId() : $field->getName();

        if ($field->getType() === 'checkbox') {

            return '<label for="' . Helper::escape($id) . '" class="admin-form-check-label">'
            . Helper::escape($field->getLabel())
            . '</label>';
        }

        return '<label for="' . Helper::escape($id) . '">'
            . Helper::escape($field->getLabel())
            . '</label>';
    }

}
