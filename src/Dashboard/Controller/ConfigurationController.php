<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Controller;

use Switchyard\Ui\Form\FormGuard;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Tollbooth\Auth\ApiKey\ApiKeyProviderInterface;
use Tollbooth\Auth\ApiKey\ListableApiKeyProviderInterface;
use Tollbooth\Dashboard\Configuration\PlanForm;
use Tollbooth\Dashboard\Configuration\Settings;
use Tollbooth\Dashboard\DashboardRouteProvider;
use Tollbooth\Dashboard\GroupCatalog;
use Tollbooth\Dashboard\Shell;
use Tollbooth\RateLimit\Plans;
use Twig\Environment;

/**
 * @internal
 */
final readonly class ConfigurationController
{
    public function __construct(
        private Settings $settings,
        private GroupCatalog $groups,
        private Shell $shell,
        private Environment $twig,
        private UrlGeneratorInterface $urls,
        private FormGuard $guard,
        private ?Plans $plans = null,
        private ?ApiKeyProviderInterface $keys = null,
    ) {
    }

    public function page(Request $request): Response
    {
        $keys = $this->keysPerPlan();
        $plans = [];
        if (null !== $this->plans) {
            foreach ($this->plans->all() as $name => $limits) {
                $plans[] = [
                    'name' => $name,
                    'limits' => $limits,
                    'keys' => $keys[$name] ?? 0,
                    'default' => $name === $this->plans->defaultPlan(),
                    'anonymous' => $name === $this->plans->anonymousPlan(),
                ];
            }
        }

        return new Response($this->twig->render('@TollboothDashboard/configuration.html.twig', [
            ...$this->shell->context(null, 'configuration'),
            'plans' => $plans,
            'rate_limited' => null !== $this->plans,
            'editable' => (bool) $this->plans?->editable(),
            'keys_listed' => $this->keys instanceof ListableApiKeyProviderInterface,
            'sections' => $this->settings->sections(),
            'saved' => $request->query->get('saved'),
            'deleted' => $request->query->get('deleted'),
        ]), headers: ['Cache-Control' => 'no-store']);
    }

    /**
     * The settings of one API: its group entry and the limits its endpoints add on top of the consumer's plan.
     */
    public function api(string $group): Response
    {
        if (!$this->groups->has($group)) {
            throw new NotFoundHttpException(\sprintf('No API "%s".', $group));
        }
        $limits = [];
        foreach ($this->groups->endpoints($group) as $endpoint) {
            foreach ($endpoint->limits as $limit) {
                $limits[$limit['name']] ??= ['limit' => $limit, 'endpoints' => 0];
                ++$limits[$limit['name']]['endpoints'];
            }
        }
        ksort($limits);

        return new Response($this->twig->render('@TollboothDashboard/api_configuration.html.twig', [
            ...$this->shell->context($group, 'settings'),
            'rows' => $this->settings->group($group),
            'limits' => array_values($limits),
            'endpoints' => \count($this->groups->endpoints($group)),
            'default_plan' => $this->plans?->defaultPlan(),
        ]), headers: ['Cache-Control' => 'no-store']);
    }

    public function create(Request $request): Response
    {
        $plans = $this->editablePlans();
        $form = PlanForm::empty([] === $plans->all());
        if ($request->isMethod('POST')) {
            $this->guard->check($request, 'plan_create');
            $form = PlanForm::submit($request, null, array_keys($plans->all()));
            if ($form->valid()) {
                $plans->save($form->name, $form->limits, $form->default, $form->anonymous);

                return $this->saved($form->name);
            }
        }

        return $this->form($form, true);
    }

    public function edit(Request $request, string $plan): Response
    {
        $plans = $this->editablePlans();
        $limits = $this->stored($plans, $plan);
        $form = PlanForm::of($plan, $limits, $plan === $plans->defaultPlan(), $plan === $plans->anonymousPlan());
        if ($request->isMethod('POST')) {
            $this->guard->check($request, 'plan_edit', $plan);
            $form = PlanForm::submit($request, $plan, []);
            if ($form->valid()) {
                $plans->save($plan, $form->limits, $form->default, $form->anonymous);

                return $this->saved($plan);
            }
        }

        return $this->form($form, false);
    }

    public function delete(Request $request, string $plan): RedirectResponse
    {
        $plans = $this->editablePlans();
        $this->stored($plans, $plan);
        $this->guard->check($request, 'plan_delete', $plan);
        if (($this->keysPerPlan()[$plan] ?? 0) > 0 || \in_array($plan, [$plans->defaultPlan(), $plans->anonymousPlan()], true)) {
            throw new ConflictHttpException(\sprintf('The plan "%s" is still used by API keys or as the default or anonymous plan.', $plan));
        }
        $plans->remove($plan);

        return new RedirectResponse($this->urls->generate(DashboardRouteProvider::CONFIGURATION, ['deleted' => $plan]).'#plans-title', 303);
    }

    private function form(PlanForm $form, bool $creating): Response
    {
        return new Response($this->twig->render('@TollboothDashboard/plan_form.html.twig', [
            ...$this->shell->context(null, 'configuration'),
            'form' => $form,
            'creating' => $creating,
        ]), $form->valid() ? 200 : 422, ['Cache-Control' => 'no-store']);
    }

    private function saved(string $plan): RedirectResponse
    {
        return new RedirectResponse($this->urls->generate(DashboardRouteProvider::CONFIGURATION, ['saved' => $plan]).'#plans-title', 303);
    }

    private function editablePlans(): Plans
    {
        if (null === $this->plans || !$this->plans->editable()) {
            throw new NotFoundHttpException('Rate limit plans are edited from the dashboard only when tollbooth.rate_limit.doctrine_plans is enabled.');
        }

        return $this->plans;
    }

    /**
     * @return list<array{name: string, limit: int, window: int, scope: string}>
     */
    private function stored(Plans $plans, string $plan): array
    {
        $limits = $plans->all()[$plan] ?? null;
        if (null === $limits) {
            throw new NotFoundHttpException(\sprintf('No plan "%s".', $plan));
        }

        return $limits;
    }

    /**
     * @return array<string, int>
     */
    private function keysPerPlan(): array
    {
        if (!$this->keys instanceof ListableApiKeyProviderInterface) {
            return [];
        }

        $counts = [];
        foreach ($this->keys->all() as $key) {
            $plan = $key->plan ?? $this->plans?->defaultPlan();
            if (null !== $plan) {
                $counts[$plan] = ($counts[$plan] ?? 0) + 1;
            }
        }

        return $counts;
    }
}
