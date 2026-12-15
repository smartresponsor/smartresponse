<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Cataloging\Controller\MetricsController;
use App\Facting\Controller\Metric\FactMetricsController;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Routing\AttributeRouteControllerLoader;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Config\Loader\LoaderResolver;
use Symfony\Component\Routing\Loader\AttributeDirectoryLoader;
use Symfony\Component\Routing\Loader\AttributeFileLoader;
use Symfony\Component\Routing\Loader\YamlFileLoader;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Yaml\Yaml;

final class HostMetricsRouteOwnershipTest extends TestCase
{
    public function testHostPreservesCatalogScrapeAndSeparatesFactMetrics(): void
    {
        $root = dirname(__DIR__, 2);
        $locator = new FileLocator();
        $attributes = new AttributeRouteControllerLoader();
        $directory = new AttributeDirectoryLoader($locator, $attributes);
        $file = new AttributeFileLoader($locator, $attributes);
        $yaml = new YamlFileLoader($locator);
        $resolver = new LoaderResolver([$yaml, $directory, $file, $attributes]);

        foreach ([$yaml, $directory, $file, $attributes] as $loader) {
            $loader->setResolver($resolver);
        }

        $routes = new RouteCollection();
        $routes->addCollection($yaml->load($root.'/config/routes/cataloging.yaml'));
        $routes->addCollection($yaml->load($root.'/config/routes/facting.yaml'));

        $metricRoutes = [];
        foreach ($routes as $name => $route) {
            if (in_array($route->getPath(), ['/metrics', '/fact/metrics'], true)
                && ([] === $route->getMethods() || in_array('GET', $route->getMethods(), true))) {
                $metricRoutes[$name] = $route->getPath();
            }
        }
        ksort($metricRoutes);
        self::assertSame(['metrics' => '/metrics', 'metrics_prometheus' => '/fact/metrics'], $metricRoutes);

        $matcher = new UrlMatcher($routes, new RequestContext(method: 'GET'));
        $catalog = $matcher->match('/metrics');
        self::assertSame('metrics', $catalog['_route']);
        self::assertSame(MetricsController::class.'::metrics', $catalog['_controller']);

        $fact = $matcher->match('/fact/metrics');
        self::assertSame('metrics_prometheus', $fact['_route']);
        self::assertSame(FactMetricsController::class.'::metrics', $fact['_controller']);
    }

    public function testFactMetricsRetainsHostAdminScope(): void
    {
        $config = Yaml::parseFile(dirname(__DIR__, 2).'/config/packages/security.yaml');
        $path = '/fact/metrics';

        // The actual security access map is also qualified during the production
        // build; guard the first path-based policy covering this endpoint here.
        foreach ($config['security']['access_control'] as $rule) {
            if (!isset($rule['path']) || 1 !== preg_match('~'.$rule['path'].'~', $path)) {
                continue;
            }
            if (isset($rule['methods']) && !in_array('GET', (array) $rule['methods'], true)) {
                continue;
            }

            self::assertSame(['ROLE_ADMIN'], (array) ($rule['roles'] ?? []));
            return;
        }

        self::fail('The Host Fact metrics endpoint has no admin path policy.');
    }
}
