<?php

declare(strict_types=1);

namespace App\ViewControllers;

use App\Bundles\BrowserFeature;
use App\Bundles\BundleGenerationOptions;
use App\Bundles\BundleGenerationProfile;
use App\Bundles\BundleScaffolder;
use App\Bundles\CreateBundleTransaction;
use App\Bundles\ModelBundle;
use App\Bundles\OpenBundleTransaction;
use App\Bundles\ProjectBundleLoader;
use App\Bundles\RenameBundleTransaction;
use App\Model\Model;
use App\Model\Project;
use Exception;
use Override;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Date;
use Sabatier\Foundation\Networking\HTTPRequestMethod;
use Sabatier\Foundation\Networking\HTTPStatusCode;
use Sabatier\Foundation\Predicates\ComparisonPredicate;
use Sabatier\Foundation\Predicates\Expression;
use Sabatier\Foundation\SortDescriptor;
use Sabatier\Foundation\URL;
use Sabatier\Service\Action;
use Sabatier\Service\BadRequestException;
use Sabatier\Service\Endpoint;
use Sabatier\Service\HTMLTransformer;
use Sabatier\Service\JSONTransformer;
use Sabatier\Service\NotFoundException;
use Sabatier\Service\Outlet;
use Sabatier\Service\ViewController;
use function Sabatier\Foundation\random_color;
use const Sabatier\CoreData\ManagedObjectObjectIDKey;

/** Serves the Welcome window, where projects are created, opened, renamed and removed. */
#[Endpoint("/", transformers: [HTMLTransformer::class])]
final class WelcomeController extends ViewController
{
    #[Override]
    protected string $name = "Welcome";
    /** @var ArrayClass<string> */
    #[Override]
    protected ArrayClass $allowedMethods {
        get => new ArrayClass([HTTPRequestMethod::get, HTTPRequestMethod::post, HTTPRequestMethod::delete]);
    }
    /** @var ArrayClass<Project> */
    #[Outlet]
    private(set) ArrayClass $projects {
        /**
         * @throws Exception
         */
        get {
            if (isset($this->projects)) {
                return $this->projects;
            }
            $fetchRequest = Project::fetchRequest();
            $fetchRequest->sortDescriptors = new ArrayClass([new SortDescriptor("creationDate")]);
            return $this->projects = $this->managedObjectContext->fetch($fetchRequest);
        }
    }
    #[Outlet]
    public ?string $directory = null;
    /** @var ArrayClass<BundleGenerationProfile> */
    #[Outlet]
    public ArrayClass $profiles {
        get => new ArrayClass(BundleGenerationProfile::cases());
    }
    #[Outlet]
    public BundleGenerationProfile $selectedProfile {
        get => BundleGenerationProfile::preferred();
    }
    #[Outlet]
    public BundleGenerationOptions $options {
        get => $this->selectedProfile->options();
    }
    /** @var ArrayClass<BrowserFeature> */
    #[Outlet]
    public ArrayClass $browserFeatures {
        get => new ArrayClass(BrowserFeature::cases());
    }

    /**
     * @throws Exception
     */
    private function projectWithID(int $objectID): Project
    {
        $fetchRequest = Project::fetchRequest();
        $fetchRequest->predicate = new ComparisonPredicate(Expression::expressionForKeyPath(ManagedObjectObjectIDKey), Expression::expressionForConstantValue($objectID));
        return $this->managedObjectContext->fetch($fetchRequest)->first ?? throw new NotFoundException("Project with objectID `$objectID` was not found");

    }

    private function createProjectFromURL(URL $url): Project
    {
        $name = $url->lastPathComponent;
        $context = $this->managedObjectContext;
        $model = new Model($context);
        $model->url = new ModelBundle($url, $name)->currentVersionURL;
        $project = new Project($context);
        $project->creationDate = new Date();
        $project->name = $name;
        $project->url = $url;
        $project->color = random_color($name);
        $project->model = $model;
        return $project;
    }

    /**
     * @throws Exception
     */
    #[Action(transformers: [JSONTransformer::class])]
    public function open(): void
    {
        $parameters = $this->request->parameters;
        /** @var string $path */
        $path = $parameters["directory"] ?? throw new BadRequestException("`directory` is required");
        $url = URL::fileURL($path);
        $loader = new ProjectBundleLoader($url, $this->managedObjectContext);
        $transaction = new OpenBundleTransaction($loader);
        $transaction->execute();
        $this->managedObjectContext->save();
        $this->data = $transaction->project;
    }


    /**
     * @throws Exception
     */
    #[Action(transformers: [JSONTransformer::class])]
    public function create(): void
    {
        $parameters = $this->request->parameters;
        /** @var string $path */
        $path = $parameters["directory"] ?? throw new BadRequestException("`directory` is required");
        $options = BundleGenerationOptions::fromParameters($parameters);
        $url = URL::fileURL($path);
        $project = $this->createProjectFromURL($url);
        $scaffolder = new BundleScaffolder($url, $project, $options);
        $transaction = new CreateBundleTransaction($scaffolder, $url);
        $transaction->execute();
        $this->managedObjectContext->save();
        $this->data = $project;
    }


    /**
     * @throws Exception
     */
    #[Action(HTTPRequestMethod::patch, transformers: [JSONTransformer::class])]
    public function rename(): void
    {
        $parameters = $this->request->parameters;
        /** @var string $newName */
        $newName = $parameters["name"] ?? throw new BadRequestException("`name` is required");
        /** @var int $objectID */
        $objectID = $parameters[ManagedObjectObjectIDKey] ?? throw new BadRequestException("`objectID` is required");
        $project = $this->projectWithID($objectID);
        $transaction = new RenameBundleTransaction($project, $newName);
        $transaction->execute();
        $this->managedObjectContext->save();
        $this->data = $project;
    }

    /**
     * @throws Exception
     */
    #[Action(HTTPRequestMethod::delete)]
    public function remove(): void
    {
        /** @var int $objectID */
        $objectID = $this->request->parameters[ManagedObjectObjectIDKey] ?? throw new BadRequestException("`objectID` is required");
        $context = $this->managedObjectContext;
        $project = $this->projectWithID($objectID);
        $context->delete($project);
        $context->save();
        $this->statusCode = HTTPStatusCode::noContent;
    }
}
