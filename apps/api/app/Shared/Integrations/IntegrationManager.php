<?php

namespace App\Shared\Integrations;

use App\Shared\Integrations\Calendar\ConnectedCalendarAdapter;
use App\Shared\Integrations\DevInbox\DevInboxEmailAdapter;
use App\Shared\Integrations\DevInbox\DevInboxMessagingAdapter;
use App\Shared\Integrations\Dns\SystemDnsAdapter;
use App\Shared\Integrations\Email\ElasticEmailAdapter;
use App\Shared\Integrations\Email\FailoverEmailAdapter;
use App\Shared\Integrations\Email\PostmarkEmailAdapter;
use App\Shared\Integrations\Email\SmtpEmailAdapter;
use App\Shared\Integrations\Fake\FakeAccountingErpAdapter;
use App\Shared\Integrations\Fake\FakeAiAdapter;
use App\Shared\Integrations\Fake\FakeBackupStorageAdapter;
use App\Shared\Integrations\Fake\FakeBankingAdapter;
use App\Shared\Integrations\Fake\FakeBiometricAdapter;
use App\Shared\Integrations\Fake\FakeCalendarAdapter;
use App\Shared\Integrations\Fake\FakeCaptchaAdapter;
use App\Shared\Integrations\Fake\FakeConnectorAdapter;
use App\Shared\Integrations\Fake\FakeDnsAdapter;
use App\Shared\Integrations\Fake\FakeEInvoicingAdapter;
use App\Shared\Integrations\Fake\FakeEmailAdapter;
use App\Shared\Integrations\Fake\FakeExchangeRatesAdapter;
use App\Shared\Integrations\Fake\FakeJobBoardAdapter;
use App\Shared\Integrations\Fake\FakeLivenessAdapter;
use App\Shared\Integrations\Fake\FakeMessagingAdapter;
use App\Shared\Integrations\Fake\FakePaymentGatewayAdapter;
use App\Shared\Integrations\Fake\FakePushAdapter;
use App\Shared\Integrations\Fake\FakeSignatureAdapter;
use App\Shared\Integrations\Fake\FakeSsoAdapter;
use App\Shared\Integrations\Fake\FakeWalletPayoutAdapter;
use App\Shared\Integrations\Logging\IntegrationCallRecorder;
use App\Shared\Integrations\Ports\AccountingErpPort;
use App\Shared\Integrations\Ports\AiPort;
use App\Shared\Integrations\Ports\BackupStoragePort;
use App\Shared\Integrations\Ports\BankingPort;
use App\Shared\Integrations\Ports\BiometricPort;
use App\Shared\Integrations\Ports\CalendarPort;
use App\Shared\Integrations\Ports\CaptchaPort;
use App\Shared\Integrations\Ports\ConnectorPort;
use App\Shared\Integrations\Ports\DnsPort;
use App\Shared\Integrations\Ports\EInvoicingPort;
use App\Shared\Integrations\Ports\EmailPort;
use App\Shared\Integrations\Ports\ExchangeRatesPort;
use App\Shared\Integrations\Ports\JobBoardPort;
use App\Shared\Integrations\Ports\LivenessPort;
use App\Shared\Integrations\Ports\MessagingPort;
use App\Shared\Integrations\Ports\PaymentGatewayPort;
use App\Shared\Integrations\Ports\PushPort;
use App\Shared\Integrations\Ports\SignaturePort;
use App\Shared\Integrations\Ports\SsoPort;
use App\Shared\Integrations\Ports\WalletPayoutPort;
use App\Shared\Integrations\Sync\ConnectorGateway;
use RuntimeException;

final class IntegrationManager
{
    private ?EmailPort $emailAdapter = null;

    private ?SignaturePort $signatureAdapter = null;

    private ?MessagingPort $messagingAdapter = null;

    /** @var array<string, MessagingPort> */
    private array $messagingProviders = [];

    private ?BankingPort $bankingAdapter = null;

    private ?BiometricPort $biometricAdapter = null;

    private ?AiPort $aiAdapter = null;

    private ?ExchangeRatesPort $exchangeRatesAdapter = null;

    private ?BackupStoragePort $backupsAdapter = null;

    private ?PushPort $pushAdapter = null;

    private ?EInvoicingPort $einvoicingAdapter = null;

    private ?AccountingErpPort $accountingErpAdapter = null;

    private ?PaymentGatewayPort $paymentsAdapter = null;

    private ?CaptchaPort $captchaAdapter = null;

    private ?DnsPort $dnsAdapter = null;

    private ?LivenessPort $livenessAdapter = null;

    private ?WalletPayoutPort $walletAdapter = null;

    private ?JobBoardPort $jobBoardAdapter = null;

    private ?CalendarPort $calendarAdapter = null;

    private ?ConnectorPort $connectorOverride = null;

    private ?FakeConnectorAdapter $fakeConnector = null;

    /** @var array<string, ConnectorPort> */
    private array $connectors = [];

    private ?SsoPort $ssoAdapter = null;

    public function __construct(
        private readonly IntegrationCallRecorder $recorder,
    ) {}

    public function email(): EmailPort
    {
        if ($this->emailAdapter !== null) {
            return $this->emailAdapter;
        }

        // QA-17 · Correo real por SMTP (EMAIL_PROVIDER=smtp) en producción y en el ambiente de prueba.
        // NOT-3 · Admite varios en orden, separados por comas: el siguiente envía si el anterior falla.
        $names = array_values(array_filter(array_map('trim', explode(',', (string) config('integrations.email_provider')))));
        if ($names !== []) {
            $providers = array_map(fn (string $name): EmailPort => $this->emailProvider($name), $names);

            return $this->emailAdapter = count($providers) === 1 ? $providers[0] : new FailoverEmailAdapter($providers);
        }

        if (! app()->isProduction()) {
            $this->emailAdapter = $this->devInbox() ? new DevInboxEmailAdapter($this->recorder) : new FakeEmailAdapter($this->recorder);

            return $this->emailAdapter;
        }

        throw new RuntimeException('No live Email provider configured for production.');
    }

    private function emailProvider(string $name): EmailPort
    {
        /** @var array<string, string> $c */
        $c = array_map('strval', (array) config('integrations.email.'.$name, []));
        if (in_array($name, ['elasticemail', 'postmark'], true) && ($c['key'] ?? '') === '') {
            throw new RuntimeException('Falta la clave del proveedor de correo '.$name.'.');
        }

        return match ($name) {
            'smtp' => new SmtpEmailAdapter($this->recorder),
            'elasticemail' => new ElasticEmailAdapter($this->recorder, $this->dns(), $c['key'], $c['webhook_secret'] ?? '', $c['url']),
            'postmark' => new PostmarkEmailAdapter($this->recorder, $c['key'], $c['webhook_user'] ?? '', $c['webhook_password'] ?? '', $c['url']),
            default => throw new RuntimeException('Proveedor de correo desconocido: '.$name.'.'),
        };
    }

    public function signature(): SignaturePort
    {
        if ($this->signatureAdapter !== null) {
            return $this->signatureAdapter;
        }

        if (! app()->isProduction()) {
            $this->signatureAdapter = new FakeSignatureAdapter($this->recorder);

            return $this->signatureAdapter;
        }

        throw new RuntimeException('No live Signature provider configured for production.');
    }

    public function messaging(): MessagingPort
    {
        if ($this->messagingAdapter !== null) {
            return $this->messagingAdapter;
        }

        if (! app()->isProduction()) {
            $this->messagingAdapter = $this->devInbox() ? new DevInboxMessagingAdapter($this->recorder) : new FakeMessagingAdapter($this->recorder);

            return $this->messagingAdapter;
        }

        throw new RuntimeException('No live Messaging provider configured for production.');
    }

    /**
     * NOT-5 · Adaptador del proveedor que la organización configuró para el canal (message_channels).
     * Un proveedor nuevo se registra en config('integrations.messaging_providers') sin tocar a quien
     * envía; sin proveedor configurado se usa el adaptador por defecto (falso fuera de producción).
     */
    public function messagingFor(?string $provider): MessagingPort
    {
        if ($provider === null || $provider === '') {
            return $this->messaging();
        }
        if (isset($this->messagingProviders[$provider])) {
            return $this->messagingProviders[$provider];
        }
        /** @var array<string, class-string<MessagingPort>> $registered */
        $registered = (array) config('integrations.messaging_providers', []);
        if (isset($registered[$provider])) {
            /** @var MessagingPort $adapter */
            $adapter = app($registered[$provider]);

            return $this->messagingProviders[$provider] = $adapter;
        }

        return $this->messaging();
    }

    public function setMessagingProvider(string $provider, MessagingPort $adapter): void
    {
        $this->messagingProviders[$provider] = $adapter;
    }

    public function banking(): BankingPort
    {
        if ($this->bankingAdapter !== null) {
            return $this->bankingAdapter;
        }

        if (! app()->isProduction()) {
            $this->bankingAdapter = new FakeBankingAdapter($this->recorder);

            return $this->bankingAdapter;
        }

        throw new RuntimeException('No live Banking provider configured for production.');
    }

    public function biometric(): BiometricPort
    {
        if ($this->biometricAdapter !== null) {
            return $this->biometricAdapter;
        }

        if (! app()->isProduction()) {
            $this->biometricAdapter = new FakeBiometricAdapter($this->recorder);

            return $this->biometricAdapter;
        }

        throw new RuntimeException('No live Biometric provider configured for production.');
    }

    /** ASI-3 · Detección de vida de la selfie de marcación (ADR 0036). */
    public function liveness(): LivenessPort
    {
        if ($this->livenessAdapter !== null) {
            return $this->livenessAdapter;
        }

        if (! app()->isProduction()) {
            $this->livenessAdapter = new FakeLivenessAdapter($this->recorder);

            return $this->livenessAdapter;
        }

        throw new RuntimeException('No live Liveness provider configured for production.');
    }

    public function setLivenessAdapter(LivenessPort $adapter): void
    {
        $this->livenessAdapter = $adapter;
    }

    /** PRE-5 · Billetera digital para desembolsar adelantos. */
    public function wallet(): WalletPayoutPort
    {
        if ($this->walletAdapter !== null) {
            return $this->walletAdapter;
        }

        if (! app()->isProduction()) {
            $this->walletAdapter = new FakeWalletPayoutAdapter($this->recorder);

            return $this->walletAdapter;
        }

        throw new RuntimeException('No live wallet payout provider configured for production.');
    }

    public function setWalletAdapter(WalletPayoutPort $adapter): void
    {
        $this->walletAdapter = $adapter;
    }

    /** ATS-2 · Bolsas de empleo externas. */
    public function jobBoards(): JobBoardPort
    {
        if ($this->jobBoardAdapter !== null) {
            return $this->jobBoardAdapter;
        }

        if (! app()->isProduction()) {
            $this->jobBoardAdapter = new FakeJobBoardAdapter($this->recorder);

            return $this->jobBoardAdapter;
        }

        throw new RuntimeException('No live job board provider configured for production.');
    }

    public function setJobBoardAdapter(JobBoardPort $adapter): void
    {
        $this->jobBoardAdapter = $adapter;
    }

    /**
     * ENT-1 · INT-6 · Calendario externo de los entrevistadores. Con una integración de calendario activa el evento va al
     * calendario de cada asistente que conectó el suyo; sin ella (también en producción) se usa el calendario en memoria:
     * la invitación igual llega por correo con su archivo .ics.
     */
    public function calendar(): CalendarPort
    {
        return $this->calendarAdapter ??= new ConnectedCalendarAdapter(new FakeCalendarAdapter($this->recorder), app(ConnectorGateway::class));
    }

    public function setCalendarAdapter(CalendarPort $adapter): void
    {
        $this->calendarAdapter = $adapter;
    }

    /**
     * INT-1 · RN-INT-01 · Adaptador del conector del catálogo. Un proveedor real se registra en
     * config('integrations.connectors') (código => clase que implementa ConnectorPort) sin tocar a quien lo usa; sin
     * proveedor real, o con la integración en modo de prueba, responde el conector falso fuera de producción. En
     * producción sin proveedor real la integración queda «pendiente de integración» (RN-INT-03).
     */
    public function connector(string $connectorCode, bool $useFake = false): ConnectorPort
    {
        if ($this->connectorOverride !== null) {
            return $this->connectorOverride;
        }
        /** @var array<string, class-string<ConnectorPort>> $registered */
        $registered = (array) config('integrations.connectors', []);
        if (! $useFake && isset($registered[$connectorCode])) {
            return $this->connectors[$connectorCode] ??= app($registered[$connectorCode]);
        }
        if ($useFake || ! app()->isProduction()) {
            return $this->fakeConnector ??= new FakeConnectorAdapter($this->recorder);
        }

        throw new RuntimeException('No live connector configured for '.$connectorCode.'.');
    }

    public function setConnectorAdapter(?ConnectorPort $adapter): void
    {
        $this->connectorOverride = $adapter;
    }

    /** INT-5 · Proveedor de identidad (SAML u OIDC) registrado en config('integrations.sso_providers'); falso fuera de producción. */
    public function sso(string $protocol): SsoPort
    {
        if ($this->ssoAdapter !== null) {
            return $this->ssoAdapter;
        }
        /** @var array<string, class-string<SsoPort>> $registered */
        $registered = (array) config('integrations.sso_providers', []);
        if (isset($registered[$protocol])) {
            return app($registered[$protocol]);
        }
        if (! app()->isProduction()) {
            return $this->ssoAdapter = new FakeSsoAdapter($this->recorder);
        }

        throw new RuntimeException('No live SSO provider configured for '.$protocol.'.');
    }

    public function setSsoAdapter(?SsoPort $adapter): void
    {
        $this->ssoAdapter = $adapter;
    }

    public function ai(): AiPort
    {
        if ($this->aiAdapter !== null) {
            return $this->aiAdapter;
        }

        if (! app()->isProduction()) {
            $this->aiAdapter = new FakeAiAdapter($this->recorder);

            return $this->aiAdapter;
        }

        throw new RuntimeException('No live AI provider configured for production.');
    }

    /** CFG-7 · Fuente de tipos de cambio (sin proveedor real configurado: la falsa fuera de producción). */
    public function exchangeRates(): ExchangeRatesPort
    {
        if ($this->exchangeRatesAdapter !== null) {
            return $this->exchangeRatesAdapter;
        }

        if (! app()->isProduction()) {
            $this->exchangeRatesAdapter = new FakeExchangeRatesAdapter($this->recorder);

            return $this->exchangeRatesAdapter;
        }

        throw new RuntimeException('No live Exchange rates provider configured for production.');
    }

    /** SAS-12 · Almacenamiento de copias y entorno aislado de restauración (sin proveedor real: la falsa fuera de producción). */
    public function backups(): BackupStoragePort
    {
        if ($this->backupsAdapter !== null) {
            return $this->backupsAdapter;
        }

        if (! app()->isProduction()) {
            $this->backupsAdapter = new FakeBackupStorageAdapter($this->recorder);

            return $this->backupsAdapter;
        }

        throw new RuntimeException('No live Backup storage provider configured for production.');
    }

    /** NOT-4 · Push web (sin proveedor real todavía: la falsa fuera de producción). */
    public function push(): PushPort
    {
        if ($this->pushAdapter !== null) {
            return $this->pushAdapter;
        }

        if (! app()->isProduction()) {
            $this->pushAdapter = new FakePushAdapter($this->recorder);

            return $this->pushAdapter;
        }

        throw new RuntimeException('No live Push provider configured for production.');
    }

    /** SAS-11 · Comprobante electrónico del SaaS por un proveedor OSE o PSE (aún sin elegir: la falsa fuera de producción). */
    public function einvoicing(): EInvoicingPort
    {
        if ($this->einvoicingAdapter !== null) {
            return $this->einvoicingAdapter;
        }

        if (! app()->isProduction()) {
            $this->einvoicingAdapter = new FakeEInvoicingAdapter($this->recorder);

            return $this->einvoicingAdapter;
        }

        throw new RuntimeException('No live E-invoicing provider configured for production.');
    }

    /** PRV-3 · RN-PRV-08 · ERP contable de la empresa (se conecta por organización; la falsa fuera de producción). */
    public function accountingErp(): AccountingErpPort
    {
        if ($this->accountingErpAdapter !== null) {
            return $this->accountingErpAdapter;
        }

        if (! app()->isProduction()) {
            $this->accountingErpAdapter = new FakeAccountingErpAdapter($this->recorder);

            return $this->accountingErpAdapter;
        }

        throw new RuntimeException('No live accounting ERP provider configured for production.');
    }

    public function setAccountingErpAdapter(AccountingErpPort $adapter): void
    {
        $this->accountingErpAdapter = $adapter;
    }

    public function setEInvoicingAdapter(EInvoicingPort $adapter): void
    {
        $this->einvoicingAdapter = $adapter;
    }

    /** SAS-11 · Pasarela de cobro de la suscripción (se conecta después; la falsa fuera de producción). */
    public function payments(): PaymentGatewayPort
    {
        if ($this->paymentsAdapter !== null) {
            return $this->paymentsAdapter;
        }

        if (! app()->isProduction()) {
            $this->paymentsAdapter = new FakePaymentGatewayAdapter($this->recorder);

            return $this->paymentsAdapter;
        }

        throw new RuntimeException('No live Payment gateway configured for production.');
    }

    /** WEB-5 a WEB-7 · Antirrobot de los formularios del sitio (proveedor por elegir; la falsa fuera de producción). */
    public function captcha(): CaptchaPort
    {
        if ($this->captchaAdapter !== null) {
            return $this->captchaAdapter;
        }

        if (! app()->isProduction()) {
            $this->captchaAdapter = new FakeCaptchaAdapter($this->recorder);

            return $this->captchaAdapter;
        }

        throw new RuntimeException('No live Captcha provider configured for production.');
    }

    public function setCaptchaAdapter(CaptchaPort $adapter): void
    {
        $this->captchaAdapter = $adapter;
    }

    /** WLB-2 · Registros DNS para verificar dominios propios (el del sistema en producción; el falso fuera de ella). */
    public function dns(): DnsPort
    {
        if ($this->dnsAdapter === null) {
            $this->dnsAdapter = app()->environment('production', 'staging') ? new SystemDnsAdapter($this->recorder) : new FakeDnsAdapter($this->recorder);
        }

        return $this->dnsAdapter;
    }

    public function setDnsAdapter(DnsPort $adapter): void
    {
        $this->dnsAdapter = $adapter;
    }

    public function setPaymentsAdapter(PaymentGatewayPort $adapter): void
    {
        $this->paymentsAdapter = $adapter;
    }

    public function setPushAdapter(PushPort $adapter): void
    {
        $this->pushAdapter = $adapter;
    }

    public function setBackupsAdapter(BackupStoragePort $adapter): void
    {
        $this->backupsAdapter = $adapter;
    }

    /**
     * SAS-9 · Proveedor de cada puerto para la página de estado (falso o real); un puerto sin proveedor en
     * producción aparece como no configurado.
     *
     * @return list<array{port: string, provider: string|null, fake: bool}>
     */
    public function status(): array
    {
        $out = [];
        foreach (['email' => fn () => $this->email(), 'messaging' => fn () => $this->messaging(), 'signature' => fn () => $this->signature(),
            'banking' => fn () => $this->banking(), 'biometric' => fn () => $this->biometric(), 'ai' => fn () => $this->ai(),
            'exchange_rates' => fn () => $this->exchangeRates(), 'backups' => fn () => $this->backups(), 'push' => fn () => $this->push(),
            'einvoicing' => fn () => $this->einvoicing(), 'payments' => fn () => $this->payments(), 'accounting_erp' => fn () => $this->accountingErp()] as $port => $resolve) {
            try {
                $adapter = $resolve();
                $out[] = ['port' => $port, 'provider' => $adapter->providerName(), 'fake' => $adapter->isFake()];
            } catch (RuntimeException) {
                $out[] = ['port' => $port, 'provider' => null, 'fake' => false];
            }
        }

        return $out;
    }

    /** Desarrollo local: correo y mensajes al buzón de pruebas (config integrations.dev_inbox). */
    private function devInbox(): bool
    {
        return config('integrations.dev_inbox') === 'mailpit' && ! app()->runningUnitTests();
    }

    public function setEmailAdapter(EmailPort $adapter): void
    {
        $this->emailAdapter = $adapter;
    }

    public function setSignatureAdapter(SignaturePort $adapter): void
    {
        $this->signatureAdapter = $adapter;
    }

    public function setMessagingAdapter(MessagingPort $adapter): void
    {
        $this->messagingAdapter = $adapter;
    }

    public function setBankingAdapter(BankingPort $adapter): void
    {
        $this->bankingAdapter = $adapter;
    }

    public function setBiometricAdapter(BiometricPort $adapter): void
    {
        $this->biometricAdapter = $adapter;
    }

    public function setAiAdapter(AiPort $adapter): void
    {
        $this->aiAdapter = $adapter;
    }

    public function setExchangeRatesAdapter(ExchangeRatesPort $adapter): void
    {
        $this->exchangeRatesAdapter = $adapter;
    }
}
