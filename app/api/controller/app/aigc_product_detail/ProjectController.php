<?php
declare(strict_types=1);

namespace app\api\controller\app\aigc_product_detail;

use app\common\service\app\aigc_product_detail\Projects;
use think\Response;

final class ProjectController extends DetailController
{
    public function save(): Response
    {
        return $this->execute(fn(Projects $projects) => $projects->saveDraft($this->projectId(), $this->revision(), $this->request->post()));
    }

    public function detail(): Response
    {
        return $this->execute(fn(Projects $projects) => $projects->detail($this->projectId()));
    }

    public function preview(): Response
    {
        return $this->execute(function (Projects $projects): Response {
            $path = $projects->preview(
                $this->projectId(), (string)$this->request->get('render_hash', ''),
                $this->request->get('view') === 'cover'
            );
            return new ArtifactResponse($path, 'image/png');
        });
    }

    public function lists(): Response
    {
        return $this->execute(fn(Projects $projects) => $projects->lists((int)$this->request->get('before', 0)));
    }

    public function cancel(): Response
    {
        return $this->execute(fn(Projects $projects) => $projects->cancel($this->projectId(), $this->revision()));
    }

    public function delete(): Response
    {
        return $this->execute(fn(Projects $projects) => $projects->delete($this->projectId(), $this->revision()));
    }
}
