<?php

namespace App\Controller\REST\User;

use App\Annotations\GateKeeperProfile;
use App\Controller\Admin\AdminActionController;
use App\Controller\CustomAbstractCoreController;
use App\Entity\AdminReport;
use App\Entity\BlackboardEdit;
use App\Entity\Citizen;
use App\Entity\CitizenRankingProxy;
use App\Entity\ExternalApp;
use App\Entity\ForumUsagePermissions;
use App\Entity\GlobalPrivateMessage;
use App\Entity\Post;
use App\Entity\PrivateMessage;
use App\Entity\Town;
use App\Entity\TownAdminUser;
use App\Entity\User;
use App\Entity\UserGroup;
use App\Entity\UserGroupAssociation;
use App\Enum\AdminReportSpecification;
use App\Service\Actions\Mercure\BroadcastViaMercureAction;
use App\Service\CrowService;
use App\Service\EventProxyService;
use App\Service\JSONRequestParser;
use App\Service\Media\MediaService;
use App\Service\PermissionHandler;
use App\Service\RandomGenerator;
use App\Service\RateLimitingFactoryProvider;
use App\Service\TimeKeeperService;
use App\Service\User\UserCapabilityService;
use App\Translation\T;
use DateTime;
use Doctrine\Common\Collections\Criteria;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\Asset\Packages;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Validator\Constraints\AtLeastOneOf;
use Symfony\Component\Validator\Constraints\Blank;
use Symfony\Component\Validator\Constraints\Collection;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\Url;
use Symfony\Component\Validator\Validation;
use Throwable;

#[Route(path: '/rest/v1/user/commons', name: 'rest_user_commons_', condition: "request.headers.get('Accept') === 'application/json'")]
#[GateKeeperProfile('skip')]
class CommonsController extends CustomAbstractCoreController
{
    /**
     * @param Packages $asset
     * @return JsonResponse
     */
    #[Route(path: '', name: 'base', methods: ['GET'])]
    public function index(Packages $asset): JsonResponse {

        return new JsonResponse([
            'apps' => [
                'list' => [
                    'headline' => $this->translator->trans('Verzeichnis', [], 'global'),
                    'description' => $this->translator->trans('Die folgenden Links verweisen alle auf Web- und Fanseiten, die von Spielern kreiert wurden. Ihr findet auf ihnen zusätzliche Informationen oder nützliche Tools für das Spiel:', [], 'global'),
                    'maintenance' => $this->translator->trans('Aufgrund technischer Probleme ist der Funktionsumfang dieser externen Anwendung aktuell eingeschränkt.', [], 'global'),
                    'testMode' => $this->translator->trans('Testbetrieb', [], 'admin'),
                    'sk' => $this->translator->trans('SK: {sk}', [], 'global'),

                    'icon' => $asset->getUrl('build/images/icons/small_archive.gif'),
                    'no_icon' => $asset->getUrl('build/images/apps/null.gif'),
                ],

                'details' => [
                    'notice' => $this->translator->trans('Achtung! Der von dir ausgewählte Link, leitet dich auf eine <strong>nicht-offizielle Seite</strong> weiter (sprich: eine Fan- oder Spielerseite).', [], 'global'),
                    'warning_pk_1' => $this->translator->trans('Du hast keine Externe ID.', [], 'global'),
                    'warning_pk_2' => $this->translator->trans('Ohne diese kannst du keine externen Apps nutzen. Um eine Externe ID zu setzen, gehe in deine Seele > Einstellungen und generiere eine ID.', [], 'global'),
                    'warning_pw_1' => $this->translator->trans('Du darfst für diese Seite unter keinen Umständen dein MyHordes-Passwort verwenden!', [], 'global'),
                    'warning_pw_2' => $this->translator->trans('Auch dann nicht, wenn du dazu aufgefordert wirst!', [], 'global'),
                    'contact' => $this->translator->trans('Wenn du Fragen oder Probleme mit der Seite hast, kontaktiere bitte {contact}.', [], 'global'),
                    'notice_secure_1' => $this->translator->trans('Diese Seite ist durch eine verschlüsselte Verbindung mit dem Spiel verbunden:', [], 'global'),
                    'notice_secure_2' => $this->translator->trans('Wenn du hier unten auf "Weiter" klickst wird dein Spielername automatisch erkannt, so dass du nichts weiteres mehr eingeben musst.', [], 'global'),
                    'warning_maintenance_1' => $this->translator->trans('Diese Anwendung befindet sich im Wartungsmodus.', [], 'global'),
                    'warning_maintenance_2' => $this->translator->trans('Sei vorsichtig, das Betreten geschieht auf eigene Gefahr...', [], 'global'),
                    'confirm' => $this->translator->trans('Weiter zu {app}', [], 'global'),
                    'cancel' => $this->translator->trans('Schön hier im Warmen bleiben', [], 'global'),

                    'dev' => [
                        'help' => $this->translator->trans('Hilfe', [], 'global'),
                        'save' => $this->translator->trans('Speichern', [], 'global'),
                        'headline' => $this->translator->trans('Entwickler-Einstellungen', [], 'global'),
                        'description' => $this->translator->trans('Als Entwickler dieser Webseite kannst du hier einige Einstellungen anpassen.', [], 'global'),
                        'fields' => [
                            'email' => [
                                'title' => $this->translator->trans('Kontakt', [], 'admin'),
                                'help' => [
                                    $this->translator->trans('Diese E-Mail Adresse wird als Kontakt-Adresse angezeigt.', [], 'global'),
                                    $this->translator->trans('Alternativ zu einer E-Mail Adresse kannst du hier auch eine URL eintragen, auf der Spieler eine Kontaktmöglichkeit zu dir finden.', [], 'global'),
                                ],
                            ],
                            'url' => [
                                'title' => $this->translator->trans('URL', [], 'admin'),
                                'help' => [
                                    $this->translator->trans('Dies ist die URL, zu der Spieler weitergeleitet werden, wenn sie auf den Link klicken.', [], 'global'),
                                    $this->translator->trans('Wenn Du Spieler basierend auf ihrer Spracheinstellung zu unterschiedlichen URLs leiten möchtest, kannst du folgende Syntax verwenden: {example}', [
                                        'example' => '<code>https://example.com/{lang:en;die2nite|fr;hordes|de:die-verdammten|es:zombinoia}</code>'
                                    ], 'global')
                                ],
                            ],
                            'dev_url' => [
                                'title' => $this->translator->trans('Entwickler-URL', [], 'admin'),
                                'help' => [
                                    $this->translator->trans('Hier kannst du eine URL für eine Test- oder Entwicklungsumgebung hinterlegen (z.B. "localhost"). Du siehst dann einen zusätzlichen Button, der dich auf diese Umgebung weiterleitet. Diese URL sowie der zusätzliche Button sind ausschließlich für dich sichtbar.', [], 'global'),
                                ],
                            ],
                            'sk' => [
                                'title' => $this->translator->trans('Schlüssel', [], 'admin'),
                                'help' => [
                                    $this->translator->trans('Mit diesem Schlüssel authentifiziert sich deine Webseite gegenüber MyHordes.', [], 'global'),
                                    $this->translator->trans('Du darfst ihn keinesfalls weitergeben oder öffentlich verfügbar machen, beispielsweise in einem Code-Repository.', [], 'global'),
                                    $this->translator->trans('Wenn du den Verdacht hast, dass dein Schlüssel kompromittiert wurde, kannst du einen neuen Schlüssel anfordern.', [], 'global'),
                                    $this->translator->trans('Schlüssel regenerieren', [], 'admin'),
                                    $this->translator->trans('Wenn du deinen Schlüssel änderst, musst du diesen in deiner Anwendung austauschen. Bitte bestätige, dass du den Schlüssel jetzt austauschen möchtest, indem du die Zahl {num} eingibst.', [], 'admin'),
                                ],
                            ],
                        ]
                    ]
                ]
            ],

            'mods' => [
                'list' => [
                    'icon' => $asset->getUrl('build/images/building/small_crow.gif'),
                    'no_icon' => $asset->getUrl('build/images/apps/null.gif'),
                ],
            ],

            'clock' => [
                'panda' => $this->translator->trans('Pandämonium', [], 'game'),
                'day' => $this->translator->trans('Tag {day}', [], 'game'),
                'gametime' => $this->translator->trans('Spielzeit', [], 'game'),
                'attack' => $this->translator->trans('Zeit bis zum nächsten Zombieangriff', [], 'game'),
            ],

            'logout' => [
                'url' => $this->generateUrl('auto_logout', [], UrlGeneratorInterface::ABSOLUTE_URL),
                'title' => $this->translator->trans('Logout', [], 'soul')
            ]
        ]);
    }

    protected function decodeLanguageString(?string $url): ?string {
        if ($url === null) return null;

        while (($a = strpos( $url, '{' )) !== false && ($b = strpos( $url, '}' )) && $a < $b) {

            [$word, $options] = array_merge(explode(':', substr( $url, $a+1, $b - $a - 1 ), 2), [null]);

            $replacement = '';
            switch ($word) {
                case 'lang':
                    if (!$options) $replacement = $this->getUser()->getLanguage() ?? 'en';
                    else {
                        foreach (explode('|', $options) as $option) {
                            [$lang, $value] = array_merge(explode(';', $option, 2), [null]);
                            if ($lang === '*' || $this->getUser()->getLanguage() === $lang) {
                                $replacement = $value ?? $lang;
                                break;
                            }
                        }
                    }
                    break;
            }

            $url = substr( $url, 0, $a ) . $replacement . substr( $url, $b + 1 );
        }

        return str_replace(['{','}'], '', $url);
    }

    protected function renderApp(ExternalApp $app, MediaService $mediaService): array {
        $media = $mediaService->getSingleMediaForObject($app, 'icon');

        return [
            'id' => $app->getId(),
            'name' => $this->decodeLanguageString( $app->getName() ),
            'icon' => $media?->getSource(16, true),
            'iconSet' => $media?->getSourceSetDPI(16, true),
            'wiki' => $app->isWiki(),
            'testing' => $app->getTesting(),
            'auth' => ($app->getSecret() && !$app->getLinkOnly()),
            'pk' => ($app->getSecret() && !$app->getLinkOnly()) ? $this->getUser()->getExternalId() : null,
            'maintenance' => $app->getMaintenance() <> 0,
            'url' => $this->decodeLanguageString( $app->getUrl() ),
            'contact' => [
                'label' => $app->getContact() ?: null,
                'uri' => empty($app->getContact()) ? null : ( str_contains( $app->getContact(), '@' ) ? "mailto:{$app->getContact()}" : $app->getContact() ),
            ],
            'dev' => $app->getOwner()?->getId() === $this->getUser()->getId() ? [
                'sk' => $app->getSecret(),
                'url' => $this->decodeLanguageString( $app->getDevurl() ),
            ] : null,
        ];
    }

    /**
     * @param EntityManagerInterface $em
     * @param UserCapabilityService $capability
     * @param MediaService $mediaService
     * @return JsonResponse
     */
    #[Route(path: '/apps', name: 'app_list', methods: ['GET'])]
    public function app_list(EntityManagerInterface $em, UserCapabilityService $capability, MediaService $mediaService): JsonResponse {

        if (!$this->getUser() || !$capability->hasRole( $this->getUser(), 'ROLE_USER' ))
            return new JsonResponse([]);
        $isSubAdmin = $capability->hasRole( $this->getUser(), 'ROLE_SUB_ADMIN' );

        $criteria = new Criteria(accessRawFieldValues: true)
            ->where( Criteria::expr()->eq('active', true) );

        if (!$isSubAdmin)
            $criteria->andWhere( Criteria::expr()->orX(
                Criteria::expr()->eq('testing', false),
                Criteria::expr()->eq('owner', $this->getUser()),
            ) );

        return new JsonResponse([
            'apps' => $em->getRepository(ExternalApp::class)->matching( $criteria )
                ->map( fn(ExternalApp $app) => $this->renderApp( $app, $mediaService ) )->toArray()
        ]);

    }

    /**
     * @param ExternalApp $app
     * @param UserCapabilityService $capability
     * @param MediaService $mediaService
     * @return JsonResponse
     */
    #[Route(path: '/apps/{id<\d+>}', name: 'app_single', methods: ['GET'])]
    public function app_single(#[MapEntity(id: 'id')] ExternalApp $app, UserCapabilityService $capability, MediaService $mediaService): JsonResponse {

        if (!$this->getUser() || !$capability->hasRole( $this->getUser(), 'ROLE_USER' ))
            return new JsonResponse([]);
        $isSubAdmin = $capability->hasRole( $this->getUser(), 'ROLE_SUB_ADMIN' );

        if (!$app->getActive() || ($app->getTesting() && $app->getOwner()?->getId() !== $this->getUser()->getId()))
            return new JsonResponse([], Response::HTTP_NOT_FOUND);


        return new JsonResponse([
            'app' => $this->renderApp( $app, $mediaService ),
        ]);

    }

    /**
     * @param ExternalApp $app
     * @param EntityManagerInterface $em
     * @param JSONRequestParser $parser
     * @param BroadcastViaMercureAction $broadcast
     * @return JsonResponse
     */
    #[Route(path: '/apps/{id<\d+>}', name: 'app_patch', methods: ['PATCH'])]
    public function app_patch(#[MapEntity(id: 'id')] ExternalApp $app, EntityManagerInterface $em, JSONRequestParser $parser, BroadcastViaMercureAction $broadcast): JsonResponse {

        if ($app->getOwner() === null || $app->getOwner()->getId() !== $this->getUser()?->getId())
            return new JsonResponse([], Response::HTTP_FORBIDDEN);

        if (!$parser->has_all( ['contact','url'], true ))
            return new JsonResponse([], Response::HTTP_BAD_REQUEST);

        $violations = Validation::createValidator()->validate( array_merge($parser->all( true ), [
            'url' => preg_replace('/\{.*?\}/', 'SYMBOL', $parser->get('url')),
            'dev_url' => preg_replace('/\{.*?\}/', 'SYMBOL', $parser->get('dev_url', '')),
        ]), new Collection([
            'url' => [ new Url(message: 'a', protocols: ['http', 'https'], relativeProtocol: false) ],
            'dev_url' => [
                new AtLeastOneOf([
                    new Url(message: 'a', protocols: ['http', 'https'], relativeProtocol: false),
                    new Blank(message: 'a')
                ])
            ],
            'contact' => [
                new AtLeastOneOf([
                    new Url(message: 'a', protocols: ['http', 'https'], relativeProtocol: false),
                    new Email(message: 'v')
                ])
            ],
            ...($app->getLinkOnly() ? [] : [
                'sk' => [  ],
                'key' => [  ],
            ])
        ]) );

        if ($violations->count() > 0) return new JsonResponse([], Response::HTTP_BAD_REQUEST);

        $app->setUrl( $parser->trimmed('url') )->setContact( $parser->trimmed('contact') )->setDevurl( $parser->trimmed('dev_url') ?: null );

        $em->persist( $app->setUrl( $parser->trimmed('url') )->setContact( $parser->trimmed('contact') )->setDevurl( $parser->trimmed('dev_url') ?: null ) );
        $em->flush();

        ($broadcast)(
            'external-app-update',
            [ 'app' => $app->getId() ],
            public: !$app->getTesting(),
            users: $app->getOwner()
        );

        return new JsonResponse(['success' => true]);
    }

    /**
     * @param ExternalApp $app
     * @param EntityManagerInterface $em
     * @param RandomGenerator $rand
     * @return JsonResponse
     */
    #[Route(path: '/apps/{id<\d+>}', name: 'app_put', methods: ['PUT'])]
    public function app_put(#[MapEntity(id: 'id')] ExternalApp $app, EntityManagerInterface $em, RandomGenerator $rand): JsonResponse {
        if (!$app->getActive() || $app->getLinkOnly() || $app->getOwner() === null || $app->getOwner()->getId() !== $this->getUser()?->getId())
            return new JsonResponse([], Response::HTTP_FORBIDDEN);

        $s = '';
        for ($i = 0; $i < 32; $i++) $s .= $rand->pick(['0','1','2','3','4','5','6','7','8','9','a','b','c','d','e','f']);
        $app->setSecret( $s );

        $em->persist( $app->setSecret( $s ) );
        $em->flush();

        return new JsonResponse(['sk' => $s]);
    }

    public static function getAdminActions(): array {
        return [
            ['sort' =>  100, 'name' => T::__('Users', 'admin'),       'route' => 'admin_users'],
            ['sort' =>  300, 'name' => T::__('Foren-Mod.', 'admin'),  'route' => 'admin_reports_forum_posts'],
            ['sort' =>  400, 'name' => T::__('Kampagnen', 'admin'),   'route' => 'admin_campaigns'],
            ['sort' =>  500, 'name' => T::__('Zukunft', 'admin'),     'route' => 'admin_changelogs'],
            ['sort' =>  600, 'name' => T::__('AntiSpam', 'admin'),    'route' => 'admin_spam_domain_view'],
            ['sort' =>  700, 'name' => T::__('Apps', 'admin'),        'route' => 'admin_app_view'],
            ['sort' =>  800, 'name' => T::__('Saisons', 'admin'),     'route' => 'admin_seasons_view'],
            ['sort' =>  900, 'name' => T::__('Gruppen', 'admin'),     'route' => 'admin_group_view'],
            ['sort' => 1000, 'name' => T::__('Dateisystem', 'admin'), 'route' => 'admin_file_system_dash'],
            ['sort' => 1100, 'name' => T::__('Angriffsplan', 'admin'),'route' => 'admin_schedule_attacks'],
            ['sort' => 1200, 'name' => T::__('Art', 'admin'),         'route' => 'art_dashboard'],
        ];
    }

    public static function getCommunityActions(): array {
        return [
            //['sort' =>    0, 'name' => T::__('Dashboard', 'admin'),  'route' => 'admin_dashboard'],
            ['sort' =>  400, 'name' => T::__('Kampagnen', 'admin'),  'route' => 'admin_campaigns'],
            ['sort' =>  500, 'name' => T::__('Zukunft', 'admin'),    'route' => 'admin_changelogs'],
            ['sort' =>  600, 'name' => T::__('Kurztexte', 'admin'),  'route' => 'admin_reports_snippets'],
            ['sort' => 1200, 'name' => T::__('Art', 'admin'),        'route' => 'art_dashboard'],
        ];
    }

    public static function getArtActions(): array {
        return [
            ['sort' => 1200, 'name' => T::__('Art', 'admin'),        'route' => 'art_dashboard'],
        ];
    }

    private function permissionBasedActions(): array {
        return [
            ...($this->isGranted('list', Town::class) ? [['sort' => 200, 'name' => T::__('Städte', 'admin'),      'route' => 'admin_town_list']] : []),
        ];
    }

    /**
     * @param UserCapabilityService $capability
     * @return JsonResponse
     */
    #[Route(path: '/mods', name: 'mod_list', methods: ['GET'])]
    public function mod_list(UserCapabilityService $capability, EntityManagerInterface $entityManager): JsonResponse {

        if (!$this->getUser())
            return new JsonResponse([]);

        $hasSingularAdminOverrides = $entityManager->getRepository(TownAdminUser::class)->count(['user' => $this->getUser()]) > 0;
        if (!$capability->hasAnyRole( $this->getUser(), ['ROLE_CROW', 'ROLE_ELEVATED', 'ROLE_CHEATER', 'ROLE_ART'] ) && !$hasSingularAdminOverrides)
            return new JsonResponse([]);

        return new JsonResponse([
            'same' => $this->getUser()->getOpenModToolsSameWindow(),
            'cat' => match (true) {
                $capability->hasRole( $this->getUser(), 'ROLE_CROW' )     => $this->translator->trans('Moderation', [], 'global'),
                $capability->hasRole( $this->getUser(), 'ROLE_ELEVATED' ) => $this->translator->trans('Community-Tools', [], 'global'),
                $capability->hasRole( $this->getUser(), 'ROLE_CHEATER' )  => $this->translator->trans('Community-Tools', [], 'global'),
                default => $this->translator->trans('Community-Tools', [], 'global'),
            },
            'links' => array_map( fn(array $entry) => [
                'name' => $this->translator->trans($entry['name'], [], 'admin'),
                'url' => $this->generateUrl($entry['route']),
                'sort' => $entry['sort'] ?? 9999,
            ], [
                ...match(true) {
                    $capability->hasRole( $this->getUser(), 'ROLE_CROW' ) => self::getAdminActions(),
                    $capability->hasRole( $this->getUser(), 'ROLE_ELEVATED' ) => self::getCommunityActions(),
                    $capability->hasRole( $this->getUser(), 'ROLE_ART' ) => self::getArtActions(),
                    default => [],
                },
                ...$this->permissionBasedActions()
            ])
        ]);

    }

    /**
     * @param TimeKeeperService $timeKeeper
     * @return JsonResponse
     */
    #[Route(path: '/clock', name: 'get_clock', methods: ['GET'])]
    public function clock(TimeKeeperService $timeKeeper): JsonResponse {

        if (!$this->getUser())
            return new JsonResponse([]);

        $town = $this->getUser()->getActiveCitizen()?->getTown();

        $during_attack = $timeKeeper->isDuringAttack();
        if (!$during_attack && !$this->getUser()->getActiveCitizen()?->getAlive())
            $town = null;

        return new JsonResponse([
            'id'        => $town?->getId() ?? null,
            'type'      => $town?->getType()?->getName() ?? null,
            'desc'      => $town?->getName() ?? $this->translator->trans('Worauf warten Sie noch?', [], 'ghost'),
            'day'       => $during_attack ? -1 : ($town?->getDay() ?? -1),
            'timestamp' => new DateTime('now')->getTimestamp(),
            'attack'    => $timeKeeper->secondsUntilNextAttack(null, true),
            'offset'    => timezone_offset_get( timezone_open( date_default_timezone_get ( ) ), new DateTime() ),
            'show'      =>
                (!$this->getUser()->getActiveCitizen() && !$during_attack) ||
                ($this->getUser()->getActiveCitizen() && ($this->getUser()->getActiveCitizen()->getAlive() || $during_attack))
        ]);

    }
}
