<?php

declare(strict_types=1);

namespace App\FileWriters;

use Override;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\ObjectClass;
use Sabatier\Foundation\URL;
use Sabatier\Service\Application;
use Sabatier\Service\ApplicationDelegate;
use Sabatier\Service\PublicAccessPolicy;
use Throwable;

/** Generates the application delegate of a project, which installs a public access policy when the project is generated without security. */
final class DelegateFileWriter extends FileWriter
{
    #[Override]
    public string $name {
        get => $this->url->deletingPathExtension()->lastPathComponent;
    }
    #[Override]
    public string $contents {
        get {
            $uses = new ArrayClass([
                "use " . ObjectClass::class . ";",
                "use " . Application::class . ";",
                "use " . ApplicationDelegate::class . ";",
                "use " . Throwable::class . ";",
                "use " . Override::class . ";",
            ]);
            if (!$this->isGeneratedWithSecurity) {
                $uses->append("use " . PublicAccessPolicy::class . ";");
            }
            $content = "<?php\n";
            $content .= "\n";
            $content .= "declare(strict_types=1);\n";
            $content .= "\n";
            $content .= "namespace App;\n";
            $content .= "\n";
            $content .= $uses->sort()->join("\n");
            $content .= "\n";
            $content .= "\n";
            $content .= "class $this->name extends ObjectClass implements ApplicationDelegate\n";
            $content .= "{\n";
            $content .= "    #[Override]\n";
            $content .= "    public static function initialize(): void\n";
            $content .= "    {\n";
            $content .= "    }\n";
            $content .= "\n";
            $content .= "    #[Override]\n";
            $content .= "    public function applicationWillFinishLaunching(Application \$application): void\n";
            $content .= "    {\n";
            if (!$this->isGeneratedWithSecurity) {
                $content .= "        \$application->accessPolicy = new PublicAccessPolicy();\n";
            }
            $content .= "    }\n";
            $content .= "\n";
            $content .= "    #[Override]\n";
            $content .= "    public function applicationDidFinishLaunching(Application \$application): void\n";
            $content .= "    {\n";
            $content .= "    }\n";
            $content .= "\n";
            $content .= "    #[Override]\n";
            $content .= "    public function applicationWillTerminate(Application \$application): void\n";
            $content .= "    {\n";
            $content .= "    }\n";
            $content .= "\n";
            $content .= "    #[Override]\n";
            $content .= "    public function applicationDidCrash(Application \$application, Throwable \$throwable): void\n";
            $content .= "    {\n";
            $content .= "    }\n";
            return "$content}\n";
        }
    }
    private readonly bool $isGeneratedWithSecurity;

    /**
     * @param URL $url The destination file this writer generates.
     * @param bool $isGeneratedWithSecurity Whether the generated delegate includes the security scaffolding.
     */
    public function __construct(URL $url, bool $isGeneratedWithSecurity)
    {
        parent::__construct($url);
        $this->isGeneratedWithSecurity = $isGeneratedWithSecurity;
    }
}
