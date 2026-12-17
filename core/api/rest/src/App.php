<?php
declare(strict_types=1);

namespace Jeedom\Api\Rest;

use Slim\App as SlimApp;
use Slim\Routing\RouteCollectorProxy;

/** Assemble l’API v1. Les routes usuelles nécessitent le bootstrap du Core. */
final class App
{
    public static function create(): SlimApp
    {
        $app = Router::create();
        $app->group('/api/v1', static function (RouteCollectorProxy $api): void {
            $api->post('/mcp', (new McpController())->handle(...))->setName('mcp');
            $links = new LinksController();
            $api->get('/links/{type}/{id}', $links->get(...));

            $objects = new ObjectsController();
            $api->get('/objects', $objects->list(...));
            $api->post('/objects', $objects->create(...));
            $api->put('/objects/order', $objects->reorder(...));
            $api->get('/objects/summary', $objects->globalSummary(...));
            $api->get('/objects/backgrounds', $objects->backgrounds(...));
            $api->get('/objects/backgrounds/{category}/{file}', $objects->background(...));
            $api->post('/objects/summary/{key}/virtual', $objects->createSummaryVirtual(...));
            $api->get('/objects/{id}', $objects->get(...));
            $api->patch('/objects/{id}', $objects->update(...));
            $api->delete('/objects/{id}', $objects->delete(...));
            $api->get('/objects/{id}/children', $objects->children(...));
            $api->post('/objects/{id}/eqLogics/order-by-usage', $objects->orderEqLogicsByUsage(...));
            $api->get('/objects/{id}/summary', $objects->summary(...));
            $api->get('/objects/{id}/summary/configuration', $objects->summaryConfiguration(...));
            $api->patch('/objects/{id}/summary/configuration', $objects->updateSummaryConfiguration(...));
            $api->get('/objects/{id}/summary/{key}/eqLogics', $objects->summaryEqLogics(...));
            $api->get('/objects/{id}/image', $objects->image(...));
            $api->put('/objects/{id}/image', $objects->uploadImage(...));
            $api->delete('/objects/{id}/image', $objects->deleteImage(...));

            $eqLogics = new EqLogicsController();
            $api->get('/eqLogics', $eqLogics->list(...));
            $api->post('/eqLogics', $eqLogics->create(...));
            $api->patch('/eqLogics', $eqLogics->updateMany(...));
            $api->post('/eqLogics/delete', $eqLogics->deleteMany(...));
            $api->put('/eqLogics/order', $eqLogics->reorder(...));
            $api->get('/eqLogics/{id}', $eqLogics->get(...));
            $api->patch('/eqLogics/{id}', $eqLogics->update(...));
            $api->delete('/eqLogics/{id}', $eqLogics->delete(...));
            $api->post('/eqLogics/{id}/copy', $eqLogics->copy(...));
            $api->get('/eqLogics/{id}/usages', $eqLogics->usages(...));
            $api->post('/eqLogics/{id}/replace/preview', $eqLogics->replacePreview(...));
            $api->post('/eqLogics/{id}/replace', $eqLogics->replace(...));
            $api->put('/eqLogics/{id}/image', $eqLogics->uploadImage(...));
            $api->delete('/eqLogics/{id}/image', $eqLogics->deleteImage(...));

            $display = new DisplayController();
            $api->get('/display', $display->list(...));
            $api->put('/display/eqLogics/{id}', $display->replace(...));
            $api->delete('/display/eqLogics/{id}', $display->reset(...));

            $cmds = new CmdsController();
            $api->get('/cmds', $cmds->list(...));
            $api->post('/cmds', $cmds->create(...));
            $api->patch('/cmds', $cmds->updateMany(...));
            $api->put('/cmds/order', $cmds->reorder(...));
            $api->get('/cmds/generic-types', $cmds->genericTypes(...));
            $api->get('/cmds/{id}', $cmds->get(...));
            $api->patch('/cmds/{id}', $cmds->update(...));
            $api->delete('/cmds/{id}', $cmds->delete(...));
            $api->post('/cmds/{id}/exec', $cmds->exec(...));
            $api->get('/cmds/{id}/value', $cmds->value(...));
            $api->get('/cmds/{id}/history', $cmds->history(...));
            $api->get('/cmds/{id}/statistics', $cmds->statistics(...));
            $api->put('/cmds/{id}/history/point', $cmds->updateHistoryPoint(...));
            $api->post('/cmds/{id}/history/empty', $cmds->emptyHistory(...));
            $api->post('/cmds/{id}/history/copy', $cmds->copyHistory(...));
            $api->delete('/history/future', $cmds->removeFutureHistory(...));
            $api->get('/history/calculation', $cmds->calculatedHistory(...));
            $api->get('/history/totals', $cmds->totals(...));
            $api->get('/cmds/{id}/usages', $cmds->usages(...));

            $api->get('/references/completions', (new ReferencesController())->completions(...));

            $diagnostic = new DiagnosticController();
            $api->get('/diagnostic/references', $diagnostic->references(...));
            $api->get('/diagnostic/rules', $diagnostic->rules(...));
            $api->post('/diagnostic/expression', $diagnostic->expression(...));

            $scenarios = new ScenariosController();
            $api->get('/scenarios', $scenarios->list(...));
            $api->post('/scenarios', $scenarios->create(...));
            $api->patch('/scenarios', $scenarios->updateMany(...));
            $api->post('/scenarios/delete', $scenarios->deleteMany(...));
            $api->put('/scenarios/order', $scenarios->reorder(...));
            $api->get('/scenarios/groups', $scenarios->groups(...));
            $api->get('/scenarios/{id}', $scenarios->get(...));
            $api->patch('/scenarios/{id}', $scenarios->update(...));
            $api->delete('/scenarios/{id}', $scenarios->delete(...));
            $api->post('/scenarios/{id}/copy', $scenarios->copy(...));
            $api->post('/scenarios/{id}/start', $scenarios->start(...));
            $api->post('/scenarios/{id}/stop', $scenarios->stop(...));
            $api->get('/scenarios/{id}/log', $scenarios->log(...));
            $api->get('/scenarios/{id}/log/excerpt', $scenarios->logExcerpt(...));
            $api->delete('/scenarios/{id}/log', $scenarios->emptyLog(...));
            $api->get('/scenarios/{id}/runs', $scenarios->runs(...));
            $api->get('/scenarios/{id}/runs/{runId}', $scenarios->runDetail(...));
            $api->get('/scenarios/{id}/usages', $scenarios->usages(...));

            $variables = new VariablesController();
            $api->get('/variables', $variables->list(...));
            $api->post('/variables', $variables->create(...));
            $api->get('/variables/{id}', $variables->get(...));
            $api->patch('/variables/{id}', $variables->update(...));
            $api->delete('/variables/{id}', $variables->delete(...));
            $api->get('/variables/{id}/usages', $variables->usages(...));

            $designs = new DesignsController();
            $api->get('/designs', $designs->list(...));
            $api->post('/designs', $designs->create(...));
            $api->get('/designs/{id}', $designs->get(...));
            $api->patch('/designs/{id}', $designs->update(...));
            $api->delete('/designs/{id}', $designs->delete(...));
            $api->post('/designs/{id}/copy', $designs->copy(...));
            $api->get('/designs/{id}/background', $designs->background(...));
            $api->put('/designs/{id}/background', $designs->replaceBackground(...));
            $api->delete('/designs/{id}/background', $designs->deleteBackground(...));
            $api->post('/designs/{id}/items', $designs->createItem(...));
            $api->patch('/designs/{id}/items', $designs->moveItems(...));
            $api->put('/designs/{id}/items/order', $designs->orderItems(...));
            $api->patch('/designs/{id}/items/{itemId}', $designs->updateItem(...));
            $api->delete('/designs/{id}/items/{itemId}', $designs->deleteItem(...));
            $reportTemplates = new ReportTemplatesController();
            $api->get('/reportTemplates', $reportTemplates->list(...));
            $api->post('/reportTemplates', $reportTemplates->create(...));
            $api->get('/reportTemplates/{id}', $reportTemplates->get(...));
            $api->patch('/reportTemplates/{id}', $reportTemplates->update(...));
            $api->delete('/reportTemplates/{id}', $reportTemplates->delete(...));
            $api->post('/reportTemplates/{id}/render', $reportTemplates->render(...));
            $api->post('/reportTemplates/{id}/images', $reportTemplates->uploadImage(...));
            $api->get('/reportTemplates/{id}/images/{imageId}', $reportTemplates->image(...));
            $api->get('/reportTemplates/{id}/reports', $reportTemplates->listReports(...));
            $api->post('/reportTemplates/{id}/reports', $reportTemplates->createReport(...));
            $api->get('/reportTemplates/{id}/reports/{reportId}', $reportTemplates->downloadReport(...));
            $api->delete('/reportTemplates/{id}/reports/{reportId}', $reportTemplates->deleteReport(...));

            $notes = new NotesController();
            $api->get('/notes', $notes->list(...));
            $api->post('/notes', $notes->create(...));
            $api->get('/notes/{id}', $notes->get(...));
            $api->patch('/notes/{id}', $notes->update(...));
            $api->delete('/notes/{id}', $notes->delete(...));

            $timeline = new TimelineController();
            $api->get('/timeline', $timeline->list(...));
            $api->delete('/timeline', $timeline->empty(...));
            $api->get('/timeline/folders', $timeline->folders(...));
            $api->delete('/timeline/future', $timeline->removeFuture(...));

            $crons = new CronsController();
            $api->get('/crons', $crons->list(...));
            $api->post('/crons', $crons->create(...));
            $api->patch('/crons/{id}', $crons->update(...));
            $api->delete('/crons/{id}', $crons->delete(...));
            $api->post('/crons/{id}/start', $crons->start(...));
            $api->post('/crons/{id}/stop', $crons->stop(...));

            $config = new ConfigController();
            $api->get('/config', $config->get(...));
            $api->patch('/config', $config->update(...));

            $networkAccess = new NetworkAccessController();
            $api->get('/network/access', $networkAccess->get(...));
            $api->patch('/network/access', $networkAccess->update(...));
            $api->post('/network/dns/restart', $networkAccess->restartDns(...));

            $market = new MarketController();
            $api->get('/market/catalog', $market->catalog(...));
            $api->get('/market/connection', $market->status(...));
            $api->post('/market/connection', $market->connect(...));
            $api->delete('/market/connection', $market->disconnect(...));
            $api->post('/market/connection/synchronize', $market->synchronize(...));
            $cloud = new CloudController();
            $api->get('/cloud/services', $cloud->services(...));
            $api->get('/cloud/monitoring', $cloud->monitoring(...));
            $api->put('/cloud/monitoring', $cloud->monitoring(...));
            $api->post('/cloud/monitoring/test', $cloud->testMonitoring(...));
            $support = new SupportController();
            $api->post('/market/support/tickets', $support->create(...));
            $api->get('/market/support/access', $support->status(...));
            $api->post('/market/support/access', $support->open(...));
            $api->delete('/market/support/access', $support->close(...));

            $jeehost = new JeehostController();
            $api->get('/jeehost', $jeehost->status(...));
            $api->get('/jeehost/events', $jeehost->events(...));
            $api->get('/jeehost/metrics', $jeehost->metrics(...));
            $api->get('/jeehost/logs/sources', $jeehost->logSources(...));
            $api->get('/jeehost/logs/retention', $jeehost->logRetention(...));
            $api->put('/jeehost/logs/retention', $jeehost->saveLogRetention(...));
            $api->put('/jeehost/logs/retention/verbose', $jeehost->setLogVerbose(...));
            $api->get('/jeehost/logs/excerpt', $jeehost->logExcerpt(...));
            $api->get('/jeehost/logs/archive', $jeehost->logArchive(...));
            $api->get('/jeehost/settings/reboot-schedule', $jeehost->rebootSchedule(...));
            $api->put('/jeehost/settings/reboot-schedule', $jeehost->saveRebootSchedule(...));
            $api->get('/jeehost/settings/{section}', $jeehost->settings(...));
            $api->post('/jeehost/actions/{action}', $jeehost->action(...));
            $api->get('/jeehost/tasks/{id}', $jeehost->task(...));
            $api->post('/jeehost/management/docker/{id}/{action}', $jeehost->dockerAction(...));
            $api->get('/jeehost/management/docker/{id}/logs', $jeehost->dockerLogs(...));
            $api->get('/jeehost/management', $jeehost->management(...));
            $api->get('/jeehost/management/storage', $jeehost->storage(...));
            $api->post('/jeehost/management/storage/clean-images', $jeehost->cleanImages(...));
            $api->post('/jeehost/management/image/{action}', $jeehost->imageAction(...));
            $api->post('/jeehost/management/services/{service}/{action}', $jeehost->serviceAction(...));
            $api->get('/jeehost/management/services/{service}/logs', $jeehost->serviceLogs(...));
            $api->get('/jeehost/update', $jeehost->updateStatus(...));
            $api->post('/jeehost/update/check', $jeehost->checkUpdate(...));
            $api->post('/jeehost/update', $jeehost->startUpdate(...));

            $system = new SystemController();
            $api->get('/system', $system->get(...));
            $api->get('/system/version', $system->version(...));
            $api->get('/system/ping', $system->ping(...));
            $api->get('/system/datetime', $system->datetime(...));
            $api->get('/system/ok', $system->ok(...));
            $api->get('/system/health', $system->health(...));
            $api->post('/system/health/benchmark', $system->benchmark(...));
            $api->post('/system/reboot', $system->reboot(...));
            $api->post('/system/shutdown', $system->shutdown(...));
            $api->delete('/system/time/reference', $system->resetTimeReference(...));
            $api->post('/system/consistency', $system->consistency(...));
            $api->post('/system/permissions/repair', $system->repairPermissions(...));
            $api->post('/system/database/cleanup', $system->cleanDatabase(...));
            $api->get('/system/database/schema', $system->databaseSchema(...));
            $api->post('/system/database/schema/repair', $system->repairDatabaseSchema(...));
            $api->post('/system/database/queries', $system->queryDatabase(...));
            $api->post('/system/ssh', $system->ssh(...));

            $files = new FilesController();
            $api->get('/system/files/roots', $files->roots(...));
            $api->get('/system/files/entries', $files->entries(...));
            $api->post('/system/files/entries', $files->create(...));
            $api->delete('/system/files/entries', $files->delete(...));
            $api->get('/system/files/content', $files->read(...));
            $api->put('/system/files/content', $files->write(...));
            $api->post('/system/files/upload', $files->upload(...));
            $api->get('/system/files/download', $files->download(...));

            $messages = new MessagesController();
            $api->get('/messages', $messages->list(...));
            $api->post('/messages', $messages->add(...));
            $api->delete('/messages', $messages->clear(...));
            $api->get('/messages/count', $messages->count(...));
            $api->post('/messages/read', $messages->markAllRead(...));
            $api->post('/messages/{id}/read', $messages->markRead(...));
            $api->delete('/messages/{id}', $messages->delete(...));

            $logs = new LogsController();
            $api->get('/logs', $logs->list(...));
            $api->delete('/logs', $logs->deleteAll(...));
            $api->get('/logs/{name}', $logs->get(...));
            $api->post('/logs/{name}/entries', $logs->add(...));
            $api->get('/logs/{name}/excerpt', $logs->excerpt(...));
            $api->get('/logs/{name}/download', $logs->download(...));
            $api->delete('/logs/{name}', $logs->delete(...));
            $api->delete('/logs/{name}/contents', $logs->clear(...));

            $backups = new BackupsController();
            $api->get('/backups', $backups->list(...));
            $api->post('/backups', $backups->create(...));
            $api->post('/backups/archives', $backups->upload(...));
            $api->get('/backups/repositories', $backups->repositories(...));
            $api->get('/backups/repositories/market/status', $backups->cloudStatus(...));
            $api->post('/backups/repositories/samba/test', $backups->testSamba(...));
            $api->get('/backups/repositories/{repositoryId}/archives', $backups->remoteArchives(...));
            $api->post('/backups/repositories/{repositoryId}/archives/{id}/import', $backups->import(...));
            $api->get('/backups/{id}/archive', $backups->download(...));
            $api->delete('/backups/{id}', $backups->delete(...));
            $api->post('/backups/{id}/restore', $backups->restore(...));
            $api->post('/backups/{id}/exports', $backups->export(...));

            $api->get('/events', (new EventsController())->stream(...));

            $plugins = new PluginsController();
            $api->get('/plugins', $plugins->list(...));
            $api->get('/plugins/management', $plugins->management(...));
            $api->get('/plugins/repositories', $plugins->repositories(...));
            $api->post('/plugins/archives', $plugins->uploadArchive(...));
            $api->post('/plugins/installations/repository', $plugins->installFromRepository(...));
            $api->get('/plugins/installations/preview', $plugins->prepareInstallation(...));
            $api->post('/plugins/installations', $plugins->install(...));
            $api->get('/plugins/installations/{operationId}/status', $plugins->installation(...));
            $api->get('/plugins/{id}', $plugins->get(...));
            $api->get('/plugins/{id}/icon', $plugins->icon(...));
            $api->get('/plugins/{id}/ui/{path:.+}', $plugins->uiAsset(...));
            $api->any('/plugins/{id}/api[/{path:.+}]', $plugins->dispatchApi(...));
            $api->patch('/plugins/{id}', $plugins->update(...));
            $api->delete('/plugins/{id}', $plugins->delete(...));
            $api->get('/plugins/{id}/configuration', $plugins->getConfiguration(...));
            $api->patch('/plugins/{id}/configuration', $plugins->updateConfiguration(...));
            $api->get('/plugins/{id}/configuration/form', $plugins->getConfigurationForm(...));
            $api->get('/plugins/{id}/configuration/schema', $plugins->getConfigurationSchema(...));
            $api->get('/plugins/{id}/dependencies', $plugins->dependencies(...));
            $api->patch('/plugins/{id}/dependencies', $plugins->updateDependencies(...));
            $api->post('/plugins/{id}/dependencies/install', $plugins->installDependencies(...));
            $api->get('/plugins/{id}/daemon', $plugins->daemon(...));
            $api->patch('/plugins/{id}/daemon', $plugins->updateDaemon(...));
            $api->post('/plugins/{id}/daemon/start', $plugins->startDaemon(...));
            $api->post('/plugins/{id}/daemon/stop', $plugins->stopDaemon(...));
            $api->get('/plugins/{id}/community-post', $plugins->communityPost(...));
            $api->get('/plugins/{id}/installations/latest', $plugins->latestInstallation(...));

            $updates = new UpdatesController();
            $api->get('/updates/core/branches', $updates->coreBranches(...));
            $api->get('/updates/core/maintenance', $updates->coreMaintenance(...));
            $api->post('/updates/core/maintenance', $updates->startCoreMaintenance(...));
            $api->post('/updates/check', $updates->check(...));
            $api->get('/updates/operations/latest', $updates->latest(...));
            $api->post('/updates/operations', $updates->start(...));
            $users = new UsersController();
            $api->get('/users', $users->list(...));
            $api->post('/users', $users->create(...));
            $api->get('/users/sessions', $users->activeSessions(...));
            $api->get('/users/{id}', $users->get(...));
            $api->patch('/users/{id}', $users->update(...));
            $api->delete('/users/{id}', $users->delete(...));
            $api->get('/users/{id}/devices', $users->devices(...));
            $api->delete('/users/{id}/devices', $users->forgetDevices(...));
            $api->delete('/users/{id}/devices/{key}', $users->forgetDevice(...));
            $api->get('/users/{id}/sessions', $users->sessions(...));
            $api->post('/users/{id}/sessions', $users->createScriptSession(...));
            $api->post('/users/{id}/mcp-session', $users->createMcpSession(...));
            $api->delete('/users/{id}/sessions', $users->closeSessions(...));
            $api->delete('/users/{id}/sessions/{sessionId}', $users->closeSession(...));
            $api->delete('/users/{id}/legacy-sessions/{sessionId}', $users->closeLegacySession(...));
            $api->get('/users/{id}/rights', $users->rights(...));
            $api->put('/users/{id}/rights', $users->replaceRights(...));
            $api->post('/users/{id}/rights/copy', $users->copyRights(...));

            $api->get('/me', $users->me(...));
            $api->get('/me/menu', $users->myMenu(...));
            $menus = new MenusController();
            $api->get('/menus', $menus->list(...));
            $api->post('/menus', $menus->create(...));
            $api->get('/menus/{id}', $menus->get(...));
            $api->patch('/menus/{id}', $menus->update(...));
            $api->delete('/menus/{id}', $menus->delete(...));
            $api->patch('/me', $users->updateMe(...));
            $api->post('/me/two-factor/setup', $users->setupMyTwoFactor(...));
            $api->patch('/me/two-factor', $users->updateMyTwoFactor(...));
            $api->post('/me/sessions', $users->createScriptSession(...));
            $api->get('/me/devices', $users->myDevices(...));
            $api->delete('/me/devices', $users->forgetMyDevices(...));
            $api->delete('/me/devices/{key}', $users->forgetMyDevice(...));
            $api->get('/me/sessions', $users->mySessions(...));
            $api->delete('/me/sessions/{sessionId}', $users->closeMySession(...));
            $daemon = new DaemonController();
            $api->post('/plugins/{id}/daemon/session', $daemon->provision(...));
            $api->post('/plugins/{id}/daemon/commands/{commandId}', $daemon->updateCommand(...));
            $api->post('/plugins/{id}/daemon/messages', $daemon->receiveMessages(...));
        })->add(new Auth());
        // La connexion est accessible avant l’ouverture d’une session.
        $sessions = new SessionController();
        $app->get('/api/v1/session', $sessions->inspect(...));
        $app->post('/api/v1/session', $sessions->open(...));
        $app->post('/api/v1/session/refresh', $sessions->refresh(...));
        $app->delete('/api/v1/session', $sessions->close(...));
        $app->post('/api/v1/support/session', $sessions->openSupport(...));
        $app->add(static function ($request, $handler) use ($app) {
            if (rawurldecode($request->getUri()->getPath()) === '/api/v1/mcp' && !\config::mcpEnabled()) {
                return Json::error($app->getResponseFactory()->createResponse(), new ApiError(404, 'route_not_found', 'Route inconnue.'));
            }
            return RequestSecurity::withClientIp($request, static fn () => $handler->handle($request));
        });
        return $app;
    }
}
