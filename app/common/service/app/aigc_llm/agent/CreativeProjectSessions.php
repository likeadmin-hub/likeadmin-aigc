<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use app\common\service\app\aigc_llm\AigcLlmService;
use InvalidArgumentException;
use think\facade\Db;

final class CreativeProjectSessions
{
    // Explicit moves live in the owner's workspace preferences. An empty assignment means
    // moved out. Sessions created before this feature keep their creation-turn binding.
    private const PREFIX = 'chat-project:';

    public static function membershipSql(): string
    {
        $prefs = AgentStore::table('preference')->getTable();
        $runs = AgentStore::table('run')->getTable();
        $prefix = self::PREFIX;
        return "COALESCE((SELECT JSON_UNQUOTE(JSON_EXTRACT(p.preferences, '$.project_id')) FROM `{$prefs}` p
            WHERE p.tenant_id=s.tenant_id AND p.user_id=s.user_id AND p.workspace_key=CONCAT('{$prefix}',s.id)),
            (SELECT JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(r.preferences),r.preferences,NULL),'$._creative_project.id'))
            FROM `{$runs}` r WHERE r.tenant_id=s.tenant_id AND r.user_id=s.user_id AND r.session_id=s.id
            ORDER BY r.id LIMIT 1), '')";
    }

    public static function current(int $tenant, int $user, int $session): string
    {
        $row = AgentWorkspaceScope::sessions($tenant, $user)->alias('s')->where('s.id', $session)
            ->fieldRaw(self::membershipSql().' AS project_id')->find();
        return (string)($row['project_id'] ?? '');
    }

    private static function assign(int $tenant, int $user, int $session, string $destination): void
    {
        $key = ['tenant_id'=>$tenant, 'user_id'=>$user, 'workspace_key'=>self::PREFIX.$session];
        $data = ['preferences'=>AgentStore::encode(['project_id'=>$destination]), 'update_time'=>time()];
        if (AgentStore::table('preference')->where($key)->value('id')) {
            AgentStore::table('preference')->where($key)->update($data);
        } else {
            AgentStore::table('preference')->insert($key + $data + ['create_time'=>time()]);
        }
    }

    private static function requireIdle(int $tenant, int $user, array $sessions): void
    {
        if (AgentStore::owner('run', $tenant, $user)->whereIn('session_id', $sessions)
            ->whereIn('status', ['queued','running','waiting_tasks','awaiting_confirmation'])->value('id')) {
            throw new InvalidArgumentException('请先完成或停止项目对话中的任务');
        }
    }

    public static function move(int $tenant, int $user, array $input): array
    {
        $id = $input['session_id'] ?? null;
        $destination = $input['id'] ?? null;
        if (!is_int($id) || $id < 1 || !is_string($destination)) throw new InvalidArgumentException('项目操作无效');
        return Db::transaction(static function () use ($tenant, $user, $id, $destination, $input) {
            if (!AgentWorkspaceScope::sessions($tenant, $user)->where('id', $id)->lock(true)->find()) {
                throw new InvalidArgumentException('会话不存在');
            }
            if ($destination !== '') CreativeProjects::assertReadable($tenant, $user, $destination, true);
            $previous = self::current($tenant, $user, $id);
            if ($previous !== $destination) {
                if (($input['from'] ?? null) !== $previous) throw new InvalidArgumentException('项目已更新，请重新打开');
                self::requireIdle($tenant, $user, [$id]);
                if ($previous !== '') CreativeProjects::removeSessionFromRecent($tenant, $user, $previous, $id);
                self::assign($tenant, $user, $id, $destination);
            }
            return ['creative_project_id'=>$destination, 'creative_projects'=>CreativeProjects::catalogue($tenant, $user)];
        });
    }

    // Caller holds the project lock and owns the surrounding transaction.
    public static function remove(int $tenant, int $user, string $project, bool $deleteChats): void
    {
        $sessions = AgentWorkspaceScope::sessions($tenant, $user)->alias('s')
            ->whereRaw(self::membershipSql().' = ?', [$project])->order('s.id')->lock(true)->column('s.id');
        if ($deleteChats && $sessions) self::requireIdle($tenant, $user, $sessions);
        foreach ($sessions as $session) {
            if ($deleteChats) AigcLlmService::deleteSession($tenant, $user, (int)$session);
            else self::assign($tenant, $user, (int)$session, '');
        }
    }
}
