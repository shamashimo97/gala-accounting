<?php

namespace App\Mcp;

/** Every MCP tool, plus the actions that are deliberately not exposed (the parity test reads both). */
final class Registry
{
    private const GROUPS = [
        Tools\SystemTools::class,
        Tools\MasterDataTools::class,
        Tools\UploadTools::class,
        Tools\HostawayTools::class,
        Tools\InvoicingTools::class,
        Tools\ExpenseTools::class,
        Tools\StatementTools::class,
        Tools\LedgerTools::class,
        Tools\FinancialTools::class,
        Tools\ReconciliationTools::class,
        Tools\VatTools::class,
        Tools\BankTools::class,
        Tools\BackfillTools::class,
        Tools\ReconcileTools::class,
    ];

    /**
     * Section 6 guardrails: actions with no MCP tool, ever. A request to the screen route behind them
     * that carries a bearer token is refused with 403.
     */
    public const FORBIDDEN = [
        'PeriodLockController@unlock' => 'Unlocking a locked period is never available through the MCP.',
        'BankController@unlock' => 'Unlocking a bank cycle is the Owner\'s, in the app only.',
        'LandlordController@decideBankChange' => 'A change of landlord bank details needs a second person\'s approval in the app.',
        'FeeAgreementController@confirm' => 'Fee agreements entered or imported through the MCP are confirmed by a person in the app (fee calculation).',
        'VatController@confirmBoxes' => 'The accountant confirms each VAT201 box in the app, as a person.',
        'VatController@storeNote' => 'Notes on a VAT return are the accountant\'s, written in the app.',
        'UserController@update' => 'People and their access are managed in the app only.',
        'UserController@approve' => 'People and their access are managed in the app only.',
        'UserController@reject' => 'People and their access are managed in the app only.',
        'UserController@resetLink' => 'People and their access are managed in the app only.',
        'ViewAsController@start' => 'Viewing the app as another person is the Owner\'s, in the app only.',
        'InvitationController@store' => 'People and their access are managed in the app only.',
        'InvitationController@destroy' => 'People and their access are managed in the app only.',
        'ApiTokenController@index' => 'MCP tokens are managed by the Owner in the app only: an AI must not see or widen its own access.',
        'ApiTokenController@store' => 'MCP tokens are managed by the Owner in the app only: an AI must not see or widen its own access.',
        'ApiTokenController@revoke' => 'MCP tokens are managed by the Owner in the app only: an AI must not see or widen its own access.',
    ];

    /** Screens that only draw a form or a page whose data a tool already returns; nothing to do on their own. */
    public const UI_ONLY = [
        'LandlordController@create', 'LandlordController@edit', 'PropertyController@create', 'PropertyController@edit',
        'SupplierController@create', 'SupplierController@edit', 'ExpenseController@create', 'ExpenseController@edit',
        'LedgerController@create', 'ImportController@show', 'ReconciliationController@auditPackForm', 'BankController@upload',
        'StyleguideController@invoices', 'StyleguideController@sample', 'SecurityController', 'UserController@index',
        'InvitationController@show', 'InvitationController@accept', 'HostawayWebhookController',
        'SignUpController', 'ViewAsController@exit', // the public sign-up form and leaving View as
        'GuideController', 'TodayController', // help text and a page of counts and links; nothing to do on their own
        'ExpenseSheetController', // file upload + review screen; MCP clients use match_property + add_owner_expense
    ];

    /** @var array<string, Tool>|null */
    private ?array $tools = null;

    /** @return array<string, Tool> */
    public function all(): array
    {
        if ($this->tools !== null) {
            return $this->tools;
        }

        $this->tools = [];
        foreach (self::GROUPS as $group) {
            foreach ($group::tools() as $tool) {
                if (isset($this->tools[$tool->name])) {
                    throw new \LogicException("Duplicate MCP tool {$tool->name}.");
                }
                $this->tools[$tool->name] = $tool;
            }
        }

        return $this->tools;
    }

    public function find(string $name): ?Tool
    {
        return $this->all()[$name] ?? null;
    }

    /** @return array<string, list<string>> controller action => tools that cover it */
    public function coverage(): array
    {
        $map = [];
        foreach ($this->all() as $tool) {
            foreach ($tool->covers as $action) {
                $map[$action][] = $tool->name;
            }
        }

        return $map;
    }
}
