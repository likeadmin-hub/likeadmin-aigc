<?php
declare(strict_types=1);

namespace app\api\controller\app\aigc_product_detail;

use app\common\service\app\aigc_product_detail\Projects;
use think\Response;

final class PlanController extends DetailController
{
    public function quote(): Response
    {
        return $this->execute(fn(Projects $projects) => $projects->planningQuote($this->projectId()));
    }

    public function analyze(): Response
    {
        return $this->execute(fn(Projects $projects) => $projects->analyze(
            $this->projectId(), $this->revision(), (string)$this->request->post('idempotency_key', ''),
            (string)$this->request->post('quote_key', '')
        ));
    }

    public function save(): Response
    {
        return $this->execute(fn(Projects $projects) => $projects->savePlan(
            $this->projectId(), $this->revision(), $this->request->post('sections', [])
        ));
    }

    public function confirm(): Response
    {
        return $this->execute(fn(Projects $projects) => $projects->confirm(
            $this->projectId(), $this->revision(), (string)$this->request->post('profile_hash', ''),
            (string)$this->request->post('plan_hash', '')
        ));
    }
}
