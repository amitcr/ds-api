<?php
namespace App\Services\Http;

/**
 * Base for the scoring-engine services in app/Services/Api.
 *
 * The scoring engine is reached only over GraphQL (BaseGraphQLService); the REST client and
 * its SCORING_* settings were removed once pattern titles arrived translated through X-Lang.
 */
class BaseHttpService
{
    /**
     * GraphQL client — every service method calls the scoring engine through this.
     */
    protected ?BaseGraphQLService $graphqlClient = null;

    public function __construct()
    {
        $this->graphqlClient = new BaseGraphQLService();
    }

    /**
     * Human-readable message from the last failed GraphQL call, or null on success.
     */
    public function getLastError(): ?string
    {
        return $this->graphqlClient ? $this->graphqlClient->getLastError() : null;
    }

    /**
     * Sets the locale sent as X-Lang on subsequent GraphQL calls from this service.
     *
     * Pass the assessment's language (e.g. 'ja') so translated content — survey text, choices
     * and pattern titles — is returned. Chainable: $service->setLang($lang)->getPDFReportSnapshot($sessionId).
     *
     * @param  string $lang Language code; empty or 'en' omits the header.
     * @return $this
     */
    public function setLang(string $lang = ''): self
    {
        if ($this->graphqlClient) {
            $this->graphqlClient->setLang($lang);
        }

        return $this;
    }

    /**
     * Returns a placeholder response for GraphQL methods that are not yet implemented.
     * Callers see a clear signal instead of a silent null.
     */
    protected function graphqlNotImplemented(string $operation): object
    {
        return (object) [
            '_graphql_todo' => true,
            'operation'     => $operation,
            'message'       => "GraphQL implementation pending for [{$operation}].",
        ];
    }
}
