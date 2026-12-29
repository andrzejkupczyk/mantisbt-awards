<?php

/**
 * @return void
 */
function cast_bugnote_vote(int $bugnote_id, int $emoji, int $voter_id = 0)
{
    $table = plugin_table('bugnote_vote');
    $voter_id = $voter_id ?: auth_get_current_user_id();

    $currentVoteQuery = db_query(
        "SELECT id FROM {$table} WHERE bugnote_id = ? AND voter_id = ? AND emoji = ?",
        [$bugnote_id, $voter_id, $emoji]
    );

    if ($currentVote = db_fetch_array($currentVoteQuery)) {
        db_query("DELETE FROM {$table} WHERE id = ?", [$currentVote['id']]);

        return;
    }

    db_query(
        "INSERT INTO {$table} (bugnote_id, voter_id, emoji) VALUES (?, ?, ?)",
        [$bugnote_id, $voter_id, $emoji]
    );
}

/**
 * @param int|string|array $bugnote_ids
 */
function fetch_bugnote_votes($bugnote_ids, int $emoji = 0): array
{
    if (empty($bugnote_ids)) {
        return [];
    }

    $table = plugin_table('bugnote_vote');
    // Votes are aggregated in PHP, because string aggregation functions differ between databases
    $sql = <<<SQL
SELECT
    bugnote_id,
    emoji,
    voter_id,
    {user}.username
FROM {$table}
LEFT JOIN {user} ON {user}.id = voter_id
WHERE bugnote_id IN :bugnote_id
SQL;

    if ($emoji) {
        $sql .= ' AND emoji = :emoji';
    }

    $sql .= ' ORDER BY {user}.username ASC';

    $query = new DbQuery($sql, [
        'bugnote_id' => array_map('intval', (array) $bugnote_ids),
        'emoji' => $emoji,
    ]);

    $votes = [];
    foreach ($query->fetch_all() ?: [] as $vote) {
        $votes[$vote['bugnote_id']][$vote['emoji']][] = $vote;
    }

    $results = [];
    foreach ($votes as $bugnote_id => $bugnote_votes) {
        foreach ($bugnote_votes as $bugnote_vote => $rows) {
            $results[$bugnote_id][$bugnote_vote] = [
                'total' => count($rows),
                'voters_ids' => implode(',', array_column($rows, 'voter_id')),
                'voters_usernames' => implode(', ', array_filter(array_column($rows, 'username'))),
            ];
        }
    }

    return $results;
}

/**
 * @return void
 */
function reject_bugnote_votes(int $bugnote_id)
{
    db_query(
        'DELETE FROM ' . plugin_table('bugnote_vote') . ' WHERE bugnote_id = ?',
        [$bugnote_id]
    );
}

/**
 * @return void
 */
function reject_bug_votes(int $bug_id)
{
    db_query(
        'DELETE FROM ' . plugin_table('bugnote_vote') . ' WHERE bugnote_id IN (SELECT id FROM {bugnote} WHERE bug_id = ?)',
        [$bug_id]
    );
}
