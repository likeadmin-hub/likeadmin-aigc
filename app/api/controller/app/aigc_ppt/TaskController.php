<?php

declare(strict_types=1);

namespace app\api\controller\app\aigc_ppt;

use app\common\service\app\aigc_ppt\PptImportedTemplate;
use app\api\controller\BaseApiController;
use app\common\service\app\aigc_ppt\{PptCommunity, PptInput, PptStudio, PptWorkflow};

final class TaskController extends BaseApiController
{
    private function call(callable $action)
    {
        try {
            return $this->success('操作成功', $action((int)$this->request->tenantId, $this->userId));
        } catch (\Throwable $error) {
            return $this->fail(PptStudio::publicError($error));
        }
    }

    public function upload()
    {
        return $this->call(fn($tenant, $user) => PptInput::upload($tenant, $user, $this->request->file('file'),
            (string)$this->request->post('language', ''), $this->request->post('purpose') === 'assistant'));
    }

    public function create()
    {
        return $this->call(fn($tenant, $user) => PptStudio::create($tenant, $user, $this->request->post('', [], null)));
    }

    public function render()
    {
        $input = $this->request->post('', [], null);
        if (($input['action'] ?? '') === 'assist') return $this->call(fn($tenant,$user) => PptStudio::assist($tenant,$user,$input));
        if (($input['action'] ?? '') === 'retry_asset') {
            return $this->call(fn($tenant, $user) => PptStudio::retryAsset(
                $tenant, $user, (int)($input['id'] ?? 0), (int)($input['revision'] ?? 0), (int)($input['page'] ?? -1),
                is_string($input['slot'] ?? null) ? $input['slot'] : '',
            ));
        }
        return $this->call(fn($tenant, $user) => PptStudio::render($tenant, $user, (int)($input['id'] ?? 0), (int)($input['revision'] ?? 0), (array)($input['outline'] ?? []), (int)($input['page'] ?? -1), $input['template'] ?? null, (string)($input['instruction'] ?? '')));
    }

    public function outline()
    {
        $input = $this->request->post('', [], null);
        return $this->call(fn($tenant,$user) => match ($input['action'] ?? '') {
            'regenerate' => PptStudio::regenerateOutline($tenant, $user, $input),
            'assist_outline' => PptStudio::assist($tenant, $user, $input, true),
            default => PptStudio::startOutline($tenant, $user, $input),
        });
    }

    public function save()
    {
        $input = $this->request->post('', [], null);
        if (($input['action'] ?? '') === 'delete_conversation') {
            return $this->call(fn($tenant,$user) => PptStudio::deleteConversation($tenant,$user,$input));
        }
        if (($input['edit_version'] ?? null) === 2) {
            return $this->call(fn($tenant,$user) => PptStudio::savePages($tenant,$user,$input));
        }
        return $this->call(fn($tenant,$user) => PptStudio::save($tenant,$user,(int)($input['id'] ?? 0),(int)($input['revision'] ?? 0),(array)($input['rows'] ?? [])));
    }

    public function export()
    {
        return $this->call(fn($tenant,$user) => PptStudio::export($tenant,$user,(int)$this->request->post('id'),(int)$this->request->post('revision')));
    }

    public function exportImage()
    {
        try {
            $image = PptStudio::exportImage(
                (int)$this->request->tenantId, $this->userId, (int)$this->request->get('id'),
                (int)$this->request->get('revision'), (int)$this->request->get('page', -1), (string)$this->request->get('figure', '')
            );
            return response($image, 200, ['Content-Type'=>'image/png', 'Cache-Control'=>'private, no-store', 'X-Content-Type-Options'=>'nosniff']);
        } catch (\Throwable $error) {
            return $this->fail(PptStudio::publicError($error));
        }
    }

    public function image()
    {
        return $this->call(fn($tenant,$user) => PptInput::uploadImage($tenant,$user,$this->request->file('file')));
    }

    public function template()
    {
        if ($this->request->post('action') === 'save_version') {
            return $this->call(fn($tenant,$user) => PptImportedTemplate::saveVersion($tenant,$user,$this->request->post('',[],null)));
        }
        if ($this->request->post('source') === 'community') {
            return $this->call(fn($tenant,$user) => PptCommunity::select($tenant, $user, (int)$this->request->post('id'), (bool)$this->request->post('preview')));
        }
        return $this->call(fn($tenant,$user) => PptImportedTemplate::upload($tenant,$user,$this->request->file('file')));
    }

    public function templates()
    {
        if ($this->request->get('source') === 'community') {
            return $this->call(fn($tenant,$user) => PptCommunity::gallery($tenant, $user, (int)$this->request->get('page', 1), (string)$this->request->get('sort', 'priority'), $this->request->get()));
        }
        if ($this->request->get('preview_id')) return $this->call(fn($tenant,$user) =>
            PptImportedTemplate::preview($tenant,$user,(int)$this->request->get('preview_id'),(int)$this->request->get('layout_index',0)));
        return $this->call(fn($tenant,$user) => PptWorkflow::library($tenant,$user));
    }

    public function removeTemplate()
    {
        return $this->call(fn($tenant,$user) => PptWorkflow::forget($tenant,$user,(int)$this->request->post('id')));
    }

    public function retry()
    {
        return $this->call(fn($tenant, $user) => PptStudio::retry($tenant, $user, (int)$this->request->post('id'), (int)$this->request->post('revision'), $this->request->post('', [], null)));
    }

    public function detail()
    {
        return $this->call(fn($tenant, $user) => PptStudio::detail($tenant, $user, (int)$this->request->get('id')));
    }

    public function lists()
    {
        return $this->call(fn($tenant, $user) => PptStudio::lists(
            $tenant, $user, (int)$this->request->get('page_no', 1), $this->request->get('view') === 'recent', $this->request->get('view') === 'dashboard'
        ));
    }

    public function delete()
    {
        return $this->call(fn($tenant, $user) => PptStudio::delete($tenant, $user, (int)$this->request->post('id')));
    }
}
