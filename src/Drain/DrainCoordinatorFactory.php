<?php

// Builds the real DrainCoordinator for a worker task from its environment, and names the variable that is
// missing when the task was not set up for draining.

namespace Moonrise\Runtime\Drain;

use AsyncAws\Ssm\SsmClient;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Http\Client\Factory as HttpFactory;
use LogicException;
use Moonrise\Runtime\Aws\RoleCredentials;
use Moonrise\Runtime\Logging\LogLine;
use Moonrise\Runtime\Queue\QueueDepthLine;

final readonly class DrainCoordinatorFactory
{
    public function __construct(
        private Config $config,
        private HttpFactory $http,
        private ConsumerReadiness $readiness,
        private TaskIdentity $task,
        private LogLine $log,
        private ProtectionGate $gate,
        private QueueFactory $queues,
        private StopRequest $stop,
    ) {}

    public function make(): DrainCoordinator
    {
        $myRelease = $this->myRelease();

        return new DrainCoordinator(
            myRelease: $myRelease,
            releases: $this->releaseSource(),
            protection: new EcsAgentTaskProtection($this->http, $this->required('moonrise.ecs.agent_uri', 'ECS_AGENT_URI')),
            workers: new PidFileWorkerControl((string) $this->config->get('moonrise.drain.worker_pid_file')),
            gate: $this->gate,
            leaseMinutes: (int) $this->config->get('moonrise.drain.lease_minutes'),
            renewEveryMinutes: (int) $this->config->get('moonrise.drain.renew_every_minutes'),
            idleGraceSeconds: (int) $this->config->get('moonrise.drain.idle_grace_seconds'),
            leaseMarginMinutes: (int) $this->config->get('moonrise.drain.lease_margin_minutes'),
            heartbeat: new ReadinessHeartbeat($this->readiness, $this->task, $this->log, $myRelease),
            depth: QueueDepthLine::forWorker($this->config->get('moonrise.worker.queues'), $this->queues, $this->log, $this->task, $myRelease),
            stop: $this->stop,
            log: $this->log,
            scaleInStuckAfterMinutes: (int) $this->config->get('moonrise.drain.scale_in_refusal_report_minutes', 10),
        );
    }

    private function myRelease(): int
    {
        $release = $this->required('moonrise.release', 'MOONRISE_RELEASE');

        if (! ctype_digit($release) || (int) $release < 1) {
            throw new LogicException("Moonrise: MOONRISE_RELEASE must be a positive release number, not [{$release}].");
        }

        return (int) $release;
    }

    /**
     * Signs with the task role only: an SDK's default chain would prefer an AWS_ACCESS_KEY_ID the app set for its own
     * use (S3, say), and a release it cannot read would keep this task serving forever.
     */
    private function releaseSource(): SsmReleaseSource
    {
        $region = $this->required('moonrise.aws.region', 'AWS_REGION');
        $parameter = $this->required('moonrise.drain.release_parameter', 'MOONRISE_RELEASE_PARAMETER');

        return new SsmReleaseSource(new SsmClient(['region' => $region], RoleCredentials::forContainer(getenv())), $parameter);
    }

    private function required(string $key, string $variable): string
    {
        $value = $this->config->get($key);

        if (is_string($value) && $value !== '') {
            return $value;
        }

        throw new LogicException("Moonrise: set {$variable} so this worker task can drain safely during deploys.");
    }
}
