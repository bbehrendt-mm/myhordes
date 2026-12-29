<?php

namespace App\Controller\Admin;

use App\Annotations\AdminLogProfile;
use App\Annotations\GateKeeperProfile;
use App\Entity\ExternalApp;
use App\Entity\User;
use App\Enum\Configuration\MyHordesSetting;
use App\Response\AjaxResponse;
use App\Service\Actions\Mercure\BroadcastViaMercureAction;
use App\Service\Actions\Security\GenerateKeyAction;
use App\Service\ErrorHelper;
use App\Service\JSONRequestParser;
use App\Service\Media\MediaService;
use App\Service\RandomGenerator;
use App\Translation\T;
use Exception;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\HttpFoundation\Response;

#[Route(path: '/', condition: 'request.isXmlHttpRequest()')]
#[GateKeeperProfile(allow_during_attack: true)]
class AdminAppController extends AdminActionController
{
    /**
     * @return Response
     */
    #[Route(path: 'jx/admin/apps/all', name: 'admin_app_view')]
    public function ext_app_view(): Response
    {
        $apps = $this->entity_manager->getRepository(ExternalApp::class)->findAll();
        return $this->render( 'ajax/admin/apps/list.html.twig', $this->addDefaultTwigArgs(null, ['all_apps' => $apps]));
    }

    /**
     * @param int $id
     * @return Response
     */
    #[Route(path: 'jx/admin/apps/{id<\d+>}', name: 'admin_app_edit')]
    public function ext_app_edit(int $id): Response
    {
        T::__("Neue Anwendung registrieren", "admin");
        T::__("Änderungen an '{appname}' speichern", "admin");
        if (!$this->isGranted('ROLE_SUB_ADMIN')) $this->redirect($this->generateUrl('admin_app_view'));
        $app = $this->entity_manager->getRepository(ExternalApp::class)->find($id);
        if ($app === null) return $this->redirect($this->generateUrl('admin_app_view'));
        return $this->render( 'ajax/admin/apps/edit.html.twig', $this->addDefaultTwigArgs(null, [
            'current_app' => $app,
            'icon_max_size' => $this->conf->getGlobalConf()->get(MyHordesSetting::AvatarMaxSizeUpload)
        ]));
    }

    /**
     * @return Response
     */
    #[Route(path: 'jx/admin/apps/new', name: 'admin_app_new')]
    public function ext_app_new(): Response
    {
        if (!$this->isGranted('ROLE_SUB_ADMIN')) $this->redirect($this->generateUrl('admin_app_view'));
        return $this->render( 'ajax/admin/apps/edit.html.twig', $this->addDefaultTwigArgs(null, [
            'current_app' => null,
            'icon_max_size' => $this->conf->getGlobalConf()->get(MyHordesSetting::AvatarMaxSizeUpload)
        ]));
    }

    /**
     * @param int $id
     * @param JSONRequestParser $parser
     * @return Response
     */
    #[Route(path: 'api/admin/apps/toggle/{id<\d+>}', name: 'admin_toggle_ext_app')]
    #[AdminLogProfile(enabled: true)]
    public function ext_app_toggle(int $id, JSONRequestParser $parser, BroadcastViaMercureAction $broadcast, GenerateKeyAction $generateKey): Response {
        if (!$this->isGranted('ROLE_SUB_ADMIN')) return AjaxResponse::error( ErrorHelper::ErrorPermissionError );

        $app = $this->entity_manager->getRepository(ExternalApp::class)->find($id);
        if ($app === null ) return AjaxResponse::error( ErrorHelper::ErrorInvalidRequest );

        $app->setActive( (bool)$parser->get('on', true) );

        // Re-enabling an app after its testing period has expired grants it a new key and a new testing period
        if ($app->getActive()) {
            if ($app->isTestingExpired()) $app->restartTestingPeriod();
            if (!$app->getLinkOnly() && empty($app->getSecret())) $app->setSecret( $generateKey(32) );
        }

        $this->entity_manager->persist($app);
        try {
            $this->entity_manager->flush();
        } catch (Exception $e) {
            AjaxResponse::error( ErrorHelper::ErrorDatabaseException );
        }

        $this->logger->invoke("Admin <info>{$this->getUser()->getName()}</info> <debug>" . ($app->getActive() ? 'activated' : 'deactivated') . "</debug> app <info>{$app->getName()}</info>");

        ($broadcast)(
            $app->getActive() ? 'external-app-update' : 'external-app-delete',
                    [ 'app' => $app->getId() ],
            public: !$app->getTesting(),
            users: $app->getOwner()
        );

        return AjaxResponse::success();
    }

    /**
     * @param int $id
     * @param JSONRequestParser $parser
     * @param BroadcastViaMercureAction $broadcast
     * @return Response
     */
    #[Route(path: 'api/admin/apps/toggle/maintenance/{id<\d+>}', name: 'admin_toggle_ext_app_maintenance')]
    #[AdminLogProfile(enabled: true)]
    public function ext_app_toggle_maintenance(int $id, JSONRequestParser $parser, BroadcastViaMercureAction $broadcast): Response {
        if (!$this->isGranted('ROLE_SUB_ADMIN')) return AjaxResponse::error( ErrorHelper::ErrorPermissionError );

        $app = $this->entity_manager->getRepository(ExternalApp::class)->find($id);
        if ($app === null ) return AjaxResponse::error( ErrorHelper::ErrorInvalidRequest );

        $app->setMaintenance( (bool)$parser->get('on', true) );

        $this->entity_manager->persist($app);
        try {
            $this->entity_manager->flush();
        } catch (Exception $e) {
            AjaxResponse::error( ErrorHelper::ErrorDatabaseException );
        }

        $this->logger->invoke("Admin <info>{$this->getUser()->getName()}</info> <debug>" . ($app->getActive() ? 'activated' : 'deactivated') . "</debug> the maintenance mode for app <info>{$app->getName()}</info>");

        if ($app->getActive())
            ($broadcast)(
                        'external-app-update',
                        [ 'app' => $app->getId() ],
                public: !$app->getTesting(),
                users: $app->getOwner()
            );

        return AjaxResponse::success();
    }

	/**
	 * @param int               $id
	 * @param JSONRequestParser $parser
	 * @param RandomGenerator   $rand
	 * @return Response
	 * @throws Exception
	 */
    #[Route(path: 'api/admin/apps/register/{id<-?\d+>}', name: 'admin_update_ext_app')]
    #[AdminLogProfile(enabled: true)]
    public function ext_app_update(int $id, JSONRequestParser $parser, RandomGenerator $rand, BroadcastViaMercureAction $broadcast, MediaService $mediaService): Response
    {
        if (!$this->isGranted('ROLE_SUB_ADMIN')) return AjaxResponse::error( ErrorHelper::ErrorPermissionError );

        if (!$parser->has_all(['name','owner','contact','url'], true)) return AjaxResponse::error( ErrorHelper::ErrorInvalidRequest );

        $app = $id < 0 ? new ExternalApp() : $this->entity_manager->getRepository(ExternalApp::class)->find($id);
        if ($app === null ) return AjaxResponse::error( ErrorHelper::ErrorInvalidRequest );

        $owner = null;
        if ((int)$parser->get('owner') > 0) {
            $owner = $this->entity_manager->getRepository(User::class)->find((int)$parser->get('owner'));
            if ($owner === null) return AjaxResponse::error( ErrorHelper::ErrorInvalidRequest );
        }
        $old_app = $id < 0 ? null : clone $app;

        $app
            ->setName( $parser->get('name') )
            ->setActive( $id < 0 ? true : $app->getActive() )
            ->setContact( $parser->get('contact') )
            ->setUrl( $parser->get('url') )
            ->setOwner($owner)
            ->setTesting( (bool)$parser->get('test') )
            ->setWiki( (bool)$parser->get('wiki') )
            ->setLinkOnly( !(bool)$parser->get('flux') );

        $icon = null;
        if ($parser->get('icon') !== false) {
            if ($parser->get('icon') === null)
                $mediaService->clearMediaFromObject( $app, 'icon' );
            else {
                $icon = $parser->get_base64('icon');

                if (strlen( $icon ) > $this->conf->getGlobalConf()->get(MyHordesSetting::AvatarMaxSizeUpload))
                    return AjaxResponse::error( ErrorHelper::ErrorInvalidRequest );
            }
        }

        if ($app->getLinkOnly()) $app->setSecret(null);
        // Disabled apps without a key (e.g. because it was revoked) only get a new one once they are enabled again
        elseif ( empty($app->getSecret()) ? $app->getActive() : (bool)$parser->get('rekey') ) {
            $s = '';
            for ($i = 0; $i < 32; $i++) $s .= $rand->pick(['0','1','2','3','4','5','6','7','8','9','a','b','c','d','e','f']);
            $app->setSecret( $s );
        }

        $this->entity_manager->persist($app);
        $this->entity_manager->flush();

        if ($icon !== null) {
            $media = $mediaService->addMediaToObjectFromBinaryString( $app, $icon, null, 'icon' );
            $this->entity_manager->persist($media);
            $this->entity_manager->flush();
        }

        if($old_app !== null) {
            $this->logger->invoke("Admin <info>{$this->getUser()->getName()}</info> updated app <info>{$app->getName()}</info> infos", [
                'name' => "{$old_app->getName()} => {$app->getName()}",
                'contact' => "{$old_app->getContact()} => {$app->getContact()}",
                'url' => "{$old_app->getUrl()} => {$app->getUrl()}",
                'owner' => (($old_app->getOwner() !== null ? $old_app->getOwner()->getName() : 'null') . " => " . ($app->getOwner() !== null ? $app->getOwner()->getName() : 'null')),
                'testing' => "{$old_app->getTesting()} => {$app->getTesting()}",
                'link_only' => "{$old_app->getLinkOnly()} => {$app->getLinkOnly()}",
            ]);
        } else {
            $this->logger->invoke("Admin <info>{$this->getUser()->getName()}</info> created app <info>{$app->getName()}</info> infos", [
                'name' => $app->getName(),
                'contact' => $app->getContact(),
                'url' => $app->getUrl(),
                'owner' => ($app->getOwner() !== null ? $app->getOwner()->getName() : 'null'),
                'testing' => $app->getTesting(),
                'link_only' => $app->getLinkOnly(),
            ]);
        }

        $is_deleted =
            ($old_app?->getActive() && !$app->getActive()) ||
            (($old_app?->getActive() && !$old_app?->getTesting()) && $app->getTesting());

        ($broadcast)(
                    !$is_deleted ? 'external-app-update' : 'external-app-delete',
                    [ 'app' => $app->getId() ],
            public: !$app->getTesting(),
            users: $app->getOwner()
        );

        return AjaxResponse::success();
    }
}
