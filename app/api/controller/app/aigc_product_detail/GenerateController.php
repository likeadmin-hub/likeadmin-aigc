<?php
declare(strict_types=1);

namespace app\api\controller\app\aigc_product_detail;

use app\common\service\app\aigc_product_detail\Projects;
use think\Response;

final class GenerateController extends DetailController
{
    public function pricing(): Response
    {
        return $this->execute(fn(Projects $projects) => $projects->creationPricing(
            (string)$this->request->get('aspect_ratio', ''), $this->request->get('scene_mode'),
            (int)$this->request->get('section_count', 1)
        ));
    }

    public function start(): Response
    {
        return $this->execute(fn(Projects $projects) => $projects->start(
            $this->projectId(), $this->revision(), (string)$this->request->post('idempotency_key', ''),
            (string)$this->request->post('quote_key', ''), $this->request->post()
        ));
    }

    public function quote(): Response
    {
        return $this->execute(fn(Projects $projects) => $projects->generationQuote($this->projectId()));
    }

    public function index(): Response
    {
        return $this->execute(fn(Projects $projects) => $projects->generate(
            $this->projectId(), $this->revision(), (string)$this->request->post('plan_hash', ''),
            (string)$this->request->post('idempotency_key', ''), (string)$this->request->post('quote_key', '')
        ));
    }
}
