<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_llm\agent;

use InvalidArgumentException;
use think\facade\Db;

/** Sort each pin group by activity and use the same tuple for pagination. */
final class AgentSessionHistory
{
    private const SIZE = 20;

    public static function setPinned(int $tenant, int $user, int $id, mixed $pinned): void
    {
        if (!in_array($pinned, [0,1,'0','1'], true)) throw new InvalidArgumentException('置顶状态无效');
        AgentWorkspaceScope::assertSession($tenant, $user, $id);
        AgentWorkspaceScope::sessions($tenant, $user)->where('id', $id)->update(['is_pinned'=>(int)$pinned]);
    }

    public static function page(int $tenant, int $user, array $params): array
    {
        if ($tenant < 1 || $user < 1) {
            throw new InvalidArgumentException('请先登录');
        }
        $cursor = $params['cursor'] ?? '';
        $search = $params['search'] ?? '';
        $id = $params['session_id'] ?? null;
        if (!is_string($cursor) || !is_string($search) || mb_strlen($search) > 100
            || ($id !== null && ((!is_int($id) && !is_string($id)) || !preg_match('/^[1-9][0-9]{0,9}$/D', (string)$id)))) {
            throw new InvalidArgumentException('会话查询参数无效');
        }

        $query = AgentWorkspaceScope::sessions($tenant, $user)->alias('s');
        $membership = AgentWorkspaceScope::app() === 'aigc_llm' && AgentWorkspaceScope::filter('aigc_llm_agent_preference')
            ? CreativeProjectSessions::membershipSql() : "''";
        if (($params['view'] ?? '') === 'project') {
            $projectId = $params['creative_project_id'] ?? null;
            CreativeProjects::assertReadable($tenant, $user, $projectId);
            $query->whereRaw($membership.' = ?', [$projectId]);
        }
        if ($id !== null) {
            $query->where('s.id', (int)$id);
        }
        if ($cursor !== '') {
            if (!preg_match('/^(?:([01])_)?([0-9]{1,10})_([1-9][0-9]{0,9})$/D', $cursor, $match)) {
                throw new InvalidArgumentException('会话分页参数无效');
            }
            $query->whereRaw('(s.is_pinned, s.last_message_at, s.id) < (?, ?, ?)',
                [(int)$match[1], (int)$match[2], (int)$match[3]]);
        }

        // Fetch only the most recent snippet per session in the same query.
        $messages = Db::name('aigc_llm_message')->getTable();
        $snippet = "(SELECT LEFT(TRIM(m.content), 60) FROM `{$messages}` m
            WHERE m.tenant_id = s.tenant_id AND m.session_id = s.id AND m.delete_time = 0
            ORDER BY m.seq DESC, m.id DESC LIMIT 1)";
        $search = trim($search);
        if ($search !== '') {
            $query->whereRaw("(LOCATE(?, s.title) > 0 OR LOCATE(?, $snippet) > 0)", [$search, $search]);
        }
        $items = $query->field('s.id,s.title,s.is_pinned,s.model_code,s.last_message_at,s.update_time')
            ->fieldRaw(($membership === "''" ? '0' : PresentationThread::bookSql()).' AS template_book_id')
            ->fieldRaw($membership.' AS creative_project_id')
            ->fieldRaw("COALESCE($snippet, '') AS last_message")
            ->order(['s.is_pinned' => 'desc', 's.last_message_at' => 'desc', 's.id' => 'desc'])
            ->limit(self::SIZE + 1)->select()->toArray();
        $next = null;
        if (count($items) > self::SIZE) {
            array_pop($items);
            $last = end($items);
            $next = $last['is_pinned'] . '_' . $last['last_message_at'] . '_' . $last['id'];
        }
        return ['items' => $items, 'next_cursor' => $next];
    }
}
