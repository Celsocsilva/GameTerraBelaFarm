<?php
declare(strict_types=1);

namespace TerraBela\Admin\Http;

use TerraBela\Admin\Controllers\CampaignsController;
use TerraBela\Admin\Controllers\ConfigController;
use TerraBela\Admin\Controllers\DashboardController;
use TerraBela\Admin\Controllers\EconomyController;
use TerraBela\Admin\Controllers\PlayersController;
use TerraBela\Admin\Controllers\RulesController;
use TerraBela\Admin\Controllers\SystemController;
use TerraBela\Admin\Controllers\Controller;
use TerraBela\Admin\View\View;
use TerraBela\Http\Response;

/**
 * Tabela de rotas do backoffice: verbo + caminho (regex) + permissão RBAC -> controlador.
 * Os controladores são criados sob demanda, um por requisição.
 */
final class Router
{
    private const UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    /** @var array<class-string<Controller>,Controller> */
    private array $controllers = [];

    public function __construct(private AdminApp $a)
    {
    }

    public function route(string $sub, bool $post): Response
    {
        $u = self::UUID;
        $routes = [
            ['GET', '#^$#', 'view', fn () => $this->c(DashboardController::class)->dashboard()],
            ['POST', '#^metrics/recompute$#', 'rules.manage', fn () => $this->c(DashboardController::class)->recompute()],
            ['GET', '#^players$#', 'view', fn () => $this->c(PlayersController::class)->players()],
            ['GET', "#^players/($u)$#", 'view', fn ($m) => $this->c(PlayersController::class)->player($m[1])],
            ['POST', "#^players/($u)/wallet$#", 'wallet.adjust', fn ($m) => $this->c(PlayersController::class)->walletAdjust($m[1])],
            ['POST', "#^players/($u)/reward$#", 'players.support', fn ($m) => $this->c(PlayersController::class)->rewardGrant($m[1])],
            ['POST', "#^players/($u)/revoke$#", 'players.support', fn ($m) => $this->c(PlayersController::class)->revokeSessions($m[1])],
            ['POST', "#^players/($u)/export$#", 'players.support', fn ($m) => $this->c(PlayersController::class)->playerExport($m[1])],
            ['GET', '#^system$#', 'system.manage', fn () => $this->c(SystemController::class)->system()],
            ['POST', '#^system/backup$#', 'system.manage', fn () => $this->c(SystemController::class)->backupNow()],
            ['POST', '#^system/migrate$#', 'system.manage', fn () => $this->c(SystemController::class)->migrateNow()],
            ['GET', '#^ledger$#', 'view', fn () => $this->c(EconomyController::class)->ledger()],
            ['GET', '#^purchases$#', 'view', fn () => $this->c(EconomyController::class)->purchases()],
            ['GET', '#^products$#', 'view', fn () => $this->c(EconomyController::class)->products()],
            ['POST', '#^products$#', 'products.manage', fn () => $this->c(EconomyController::class)->productAdd()],
            ['POST', '#^products/(\d+)/deactivate$#', 'products.manage', fn ($m) => $this->c(EconomyController::class)->productDeactivate((int) $m[1])],
            ['GET', '#^config$#', 'view', fn () => $this->c(ConfigController::class)->config()],
            ['POST', '#^config/publish$#', 'config.publish', fn () => $this->c(ConfigController::class)->configPublish()],
            ['POST', '#^config/retire$#', 'config.publish', fn () => $this->c(ConfigController::class)->configRetire()],
            ['GET', '#^events$#', 'view', fn () => $this->c(ConfigController::class)->events()],
            ['GET', '#^campaigns$#', 'view', fn () => $this->c(CampaignsController::class)->campaigns()],
            ['POST', '#^campaigns$#', 'campaigns.manage', fn () => $this->c(CampaignsController::class)->campaignCreate()],
            ['GET', '#^campaigns/(\d+)$#', 'view', fn ($m) => $this->c(CampaignsController::class)->campaign((int) $m[1])],
            ['POST', '#^campaigns/(\d+)/(schedule|cancel|test)$#', 'campaigns.manage', fn ($m) => $this->c(CampaignsController::class)->campaignAction((int) $m[1], $m[2])],
            ['GET', '#^rules$#', 'view', fn () => $this->c(RulesController::class)->rules()],
            ['POST', '#^rules$#', 'rules.manage', fn () => $this->c(RulesController::class)->ruleCreate()],
            ['GET', '#^rules/(\d+)$#', 'view', fn ($m) => $this->c(RulesController::class)->rule((int) $m[1])],
            ['POST', '#^rules/(\d+)/(dryrun|run|activate|pause)$#', 'rules.manage', fn ($m) => $this->c(RulesController::class)->ruleAction((int) $m[1], $m[2])],
            ['GET', '#^experiments$#', 'view', fn () => $this->c(ConfigController::class)->experiments()],
            ['POST', '#^experiments$#', 'experiments.manage', fn () => $this->c(ConfigController::class)->experimentCreate()],
            ['GET', '#^experiments/(\d+)$#', 'view', fn ($m) => $this->c(ConfigController::class)->experiment((int) $m[1])],
            ['POST', '#^experiments/(\d+)/(start|stop)$#', 'experiments.manage', fn ($m) => $this->c(ConfigController::class)->experimentAction((int) $m[1], $m[2])],
            ['GET', '#^calendar$#', 'view', fn () => $this->c(CampaignsController::class)->calendar()],
            ['GET', '#^audit$#', 'audit.view', fn () => $this->c(SystemController::class)->audit()],
            ['GET', '#^users$#', 'users.manage', fn () => $this->c(SystemController::class)->users()],
            ['POST', '#^users$#', 'users.manage', fn () => $this->c(SystemController::class)->userCreate()],
            ['POST', '#^users/(\d+)/(disable|enable|reset)$#', 'users.manage', fn ($m) => $this->c(SystemController::class)->userAction((int) $m[1], $m[2])],
            ['GET', '#^account$#', 'view', fn () => $this->c(SystemController::class)->account()],
            ['POST', '#^account/(password|totp-start|totp-confirm|totp-disable)$#', 'view', fn ($m) => $this->c(SystemController::class)->accountAction($m[1])],
        ];
        $method = $post ? 'POST' : 'GET';
        foreach ($routes as [$verb, $re, $perm, $fn]) {
            if ($verb === $method && preg_match($re, $sub, $m)) {
                return $this->a->can($perm) ? $fn($m) : $this->a->forbidden();
            }
        }
        return $this->a->render('Página não encontrada', '<p><a href="' . View::h($this->a->view->url('')) . '">Voltar ao painel</a></p>', '', 404);
    }

    /** @template T of Controller @param class-string<T> $class @return T */
    private function c(string $class): Controller
    {
        return $this->controllers[$class] ??= new $class($this->a);
    }
}
