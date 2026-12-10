<?php

declare(strict_types=1);

namespace app\api\controller\app\aigc_ppt;

use app\api\controller\BaseApiController;
use app\common\service\app\aigc_ppt\{PptInput, PptStudio, PptWorkflow};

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
        return $this->call(fn($tenant, $user) => PptInput::upload($tenant, $user, $this->request->file('file')));
    }

    public function create()
    {
        return $this->call(fn($tenant, $user) => PptStudio::create($tenant, $user, $this->request->post('', [], null)));
    }

    public function render()
    {
        $input = $this->request->post('', [], null);
        if (($input['action'] ?? '') === 'assist') return $this->call(fn($tenant,$user) => PptStudio::assist($tenant,$user,$input));
        return $this->call(fn($tenant, $user) => PptStudio::render($tenant, $user, (int)($input['id'] ?? 0), (int)($input['revision'] ?? 0), (array)($input['outline'] ?? []), (int)($input['page'] ?? -1), $input['template'] ?? null, (string)($input['instruction'] ?? '')));
    }

    public function design()
    {
        $input = $this->request->post('',[],null);
        return $this->call(fn($tenant,$user) => PptStudio::chooseDesign($tenant,$user,(int)($input['id'] ?? 0),(int)($input['revision'] ?? 0),(int)($input['choice'] ?? -1)));
    }

    public function outline()
    {
        return $this->call(fn($tenant,$user) => PptStudio::startOutline($tenant,$user,$this->request->post('',[],null)));
    }

    public function save()
    {
        $input = $this->request->post('', [], null);
        return $this->call(fn($tenant,$user) => PptStudio::save($tenant,$user,(int)($input['id'] ?? 0),(int)($input['revision'] ?? 0),(array)($input['rows'] ?? [])));
    }

    public function export()
    {
        return $this->call(fn($tenant,$user) => PptStudio::export($tenant,$user,(int)$this->request->post('id'),(int)$this->request->post('revision')));
    }

    public function image()
    {
        return $this->call(fn($tenant,$user) => PptInput::uploadImage($tenant,$user,$this->request->file('file')));
    }

    public function illustrate()
    {
        return $this->call(fn($tenant,$user) => PptStudio::illustrate($tenant,$user,$this->request->post('',[],null)));
    }

    public function template()
    {
        return $this->call(fn($tenant,$user) => PptWorkflow::remember($tenant,$user,PptInput::template($this->request->file('file'))));
    }

    public function templates()
    {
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
            $tenant, $user, (int)$this->request->get('page_no', 1), $this->request->get('view') === 'recent'
        ));
    }

    public function delete()
    {
        return $this->call(fn($tenant, $user) => PptStudio::delete($tenant, $user, (int)$this->request->post('id')));
    }
}
