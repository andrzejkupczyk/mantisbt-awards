<?php

declare(strict_types=1);

use Slim\App;
use Slim\Http\Request;
use Slim\Http\Response;

require_once __DIR__ . '/core/awards_api.php';

final class AwardsPlugin extends MantisPlugin
{
    /**
     * @var array
     */
    protected $emojis = [
        0x1F44D => '👍',
        0x1F44E => '👎',
    ];

    /**
     * @var array|null
     */
    protected $votes = null;

    public function register()
    {
        $this->name = plugin_lang_get('name');
        $this->description = plugin_lang_get('description');
        $this->requires = ['MantisCore' => '2.25.0'];
        $this->version = '1.0.4';
        $this->author = 'Andrzej Kupczyk';
        $this->contact = 'kontakt@andrzejkupczyk.pl';
        $this->url = 'https://github.com/andrzejkupczyk/mantisbt-awards';
    }

    public function hooks(): array
    {
        return [
            'EVENT_BUG_DELETED' => 'handleBugDeleted',
            'EVENT_BUGNOTE_DELETED' => 'handleBugnoteDeleted',
            'EVENT_LAYOUT_RESOURCES' => 'handleLayoutResources',
            'EVENT_REST_API_ROUTES' => 'handleRestApiRoutes',
            'EVENT_VIEW_BUGNOTE' => 'handleViewBugnote',
            'EVENT_VIEW_BUGNOTES_START' => 'handleViewBugnotesStart',
        ];
    }

    public function schema(): array
    {
        return [
            ['CreateTableSQL', [
                plugin_table('bugnote_vote'),
                'id I UNSIGNED PRIMARY NOTNULL AUTOINCREMENT,
                bugnote_id I UNSIGNED NOTNULL,
                voter_id I UNSIGNED NOTNULL,
                emoji I UNSIGNED NOTNULL',
                ['mysql' => 'ENGINE=MyISAM DEFAULT CHARSET=utf8', 'pgsql' => 'WITHOUT OIDS'],
            ]],
            ['CreateIndexSQL', [
                'idx_bugnote_vote_bugnote_id',
                plugin_table('bugnote_vote'),
                'bugnote_id',
            ]],
            ['CreateIndexSQL', [
                'idx_bugnote_vote_voter_id_emoji',
                plugin_table('bugnote_vote'),
                'voter_id,emoji',
            ]],
        ];
    }

    public function config(): array
    {
        return [
            'emojis' => $this->emojis,
        ];
    }

    /**
     * @return void
     */
    public function displayBugnoteAwards(int $bugnoteId)
    {
        $votes = is_array($this->votes)
            ? $this->votes
            : fetch_bugnote_votes($bugnoteId);

        include __DIR__ . '/components/list.php';
    }

    /**
     * Deleting an issue removes its comments without signalling EVENT_BUGNOTE_DELETED
     *
     * @return void
     */
    public function handleBugDeleted(string $event, int $bugId)
    {
        reject_bug_votes($bugId);
    }

    /**
     * @return void
     */
    public function handleBugnoteDeleted(string $event, int $bugId, int $bugnoteId)
    {
        reject_bugnote_votes($bugnoteId);
    }

    /**
     * @return void
     */
    public function handleLayoutResources()
    {
        if (is_page_name('view.php')) {
            printf("\t<script src=\"%s\"></script>\n", plugin_file('htmx.min.js'));
        }
    }

    /**
     * @param array{app: \Slim\App} $payload
     *
     * @return void
     */
    public function handleRestApiRoutes(string $event, array $payload)
    {
        $plugin = $this;

        $payload['app']->group(plugin_route_group(), function (App $app) use ($plugin) {
            $app->post('/votes', [$plugin, 'castVote']);
        });
    }

    /**
     * @param string $event
     * @param int $bugId
     * @param int $bugnoteId
     * @param bool $isPrivate
     *
     * @return void
     */
    public function handleViewBugnote(string $event, int $bugId, int $bugnoteId, bool $isPrivate)
    {
        $this->displayBugnoteAwards($bugnoteId);
    }

    /**
     * @param \BugnoteData[] $bugnotes
     *
     * @return void
     */
    public function handleViewBugnotesStart(string $event, int $bugId, array $bugnotes)
    {
        $this->votes = fetch_bugnote_votes(array_column($bugnotes, 'id'));
    }

    public function castVote(Request $request, Response $response): Response
    {
        $bugnoteId = (int) $request->getParam('bugnote_id');
        $emoji = (int) $request->getParam('emoji');

        if (current_user_is_anonymous()) {
            return $response->withStatus(403);
        }

        if (!bugnote_exists($bugnoteId)) {
            return $response->withStatus(404);
        }

        if (!$this->canViewBugnote($bugnoteId)) {
            return $response->withStatus(403);
        }

        // REST requests don't set the plugin context, which plugin_* functions rely on
        plugin_push_current($this->basename);

        if (array_key_exists($emoji, (array) plugin_config_get('emojis'))) {
            cast_bugnote_vote($bugnoteId, $emoji);
            $this->displayBugnoteAwards($bugnoteId);
        } else {
            $response = $response->withStatus(400);
        }

        plugin_pop_current();

        return $response;
    }

    /**
     * Checks whether the current user may see the comment and the issue it belongs to.
     * Also switches to the issue's project, so that its configuration applies.
     */
    private function canViewBugnote(int $bugnoteId): bool
    {
        global $g_project_override;

        $bugId = (int) bugnote_get_field($bugnoteId, 'bug_id');
        $g_project_override = (int) bug_get_field($bugId, 'project_id');

        if (!access_has_bug_level(config_get('view_bug_threshold'), $bugId)) {
            return false;
        }

        return (int) bugnote_get_field($bugnoteId, 'view_state') !== VS_PRIVATE
            || bugnote_is_user_reporter($bugnoteId, auth_get_current_user_id())
            || access_has_bug_level(config_get('private_bugnote_threshold'), $bugId);
    }
}
