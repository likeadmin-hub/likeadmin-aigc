<?php
declare(strict_types=1);

namespace app\api\controller\app\aigc_product_detail;

use app\common\service\app\aigc_product_detail\Projects;
use think\Response;

final class ExportController extends DetailController
{
    public function create(): Response
    {
        return $this->execute(fn(Projects $projects) => $projects->requestExport(
            $this->projectId(), $this->revision(), (string)$this->request->post('render_hash', ''),
            (string)$this->request->post('format', ''), (string)$this->request->post('idempotency_key', ''),
            $this->request->post('alt_text')
        ));
    }

    public function detail(): Response
    {
        return $this->execute(fn(Projects $projects) => $projects->exportDetail(
            $this->projectId(), (int)$this->request->get('job_id', 0)
        ));
    }

    public function download(): Response
    {
        return $this->execute(function (Projects $projects): Response {
            $file = $projects->exportFile($this->projectId(), (int)$this->request->get('job_id', 0));
            $mime = str_ends_with($file['name'], '.png') ? 'image/png' : 'application/zip';
            return new ArtifactResponse($file['path'], $mime, $file['name']);
        });
    }
}
