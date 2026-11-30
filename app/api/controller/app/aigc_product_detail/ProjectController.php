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
            $section = (string)$this->request->get('section', '');
            $hash = (string)$this->request->get('render_hash', '');
            $view = $this->request->get('view');
            $path = $view === 'partial'
                ? $projects->previewPanel($this->projectId(), $section, $hash)
                : $projects->preview($this->projectId(), $hash, $view === 'cover', $section);
            return new ArtifactResponse($path, 'image/png');
        });
    }

    public function removeSection(): Response
    {
        return $this->execute(fn(Projects $projects) => $projects->removeSection(
            $this->projectId(), $this->revision(), (string)$this->request->post('render_hash', ''),
            (string)$this->request->post('section', ''), (string)$this->request->post('idempotency_key', '')
        ));
    }

    public function removal(): Response
    {
        return $this->execute(fn(Projects $projects) => $projects->removal(
            $this->projectId(), (int)$this->request->get('job_id', 0)
        ));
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
