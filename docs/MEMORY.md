# Embeddings & Vector Stores

php-agents provides embedding providers and vector stores for semantic similarity search. These are framework primitives — your application decides how to integrate them with agent toolkits and storage.

## Host-managed retrieval

The application owns memory, retention and retrieval. It can keep a search index
alongside its own data or expose a scoped search tool through [MCP](TOOLS-AND-TOOLKITS.md).
Enforce project and user access before returning results. Pass the selected passages
as context or tool results. An application using a remote index can skip the local
vector store and embedding examples below.

## Architecture

```mermaid
graph TB
    subgraph "Vector Search"
        VSI[VectorStoreInterface]
        IMVS[InMemoryVectorStore]
        VSI --> IMVS
    end

    subgraph "Embeddings"
        EPI[EmbeddingProviderInterface]
        OEP[OllamaEmbeddingProvider]
        OAEP[OpenAIEmbeddingProvider]
        EPI --> OEP
        EPI --> OAEP
    end

    EPI --> VSI
```

## Vector Stores

For semantic similarity search (finding memories by meaning rather than exact text), use a vector store with an embedding provider. Both work on `CarmeloSantana\PHPAgents\Memory\Document`: its `content`, a `sourceType` and `sourceName` (default `memory` and `''`), `metadata` and an optional `id`. A store keeps only documents that carry an embedding.

### InMemoryVectorStore

A simple in-memory vector store for development and small datasets:

```php
<?php

use CarmeloSantana\PHPAgents\Embedding\OllamaEmbeddingProvider;
use CarmeloSantana\PHPAgents\Memory\Document;
use CarmeloSantana\PHPAgents\VectorStore\InMemoryVectorStore;

$embedder = new OllamaEmbeddingProvider(modelName: 'nomic-embed-text');
$vectorStore = new InMemoryVectorStore();

// Embed and store documents
$vectorStore->addDocuments($embedder->embedDocuments([
    new Document('PHP is a server-side scripting language', id: 'php-desc'),
    new Document('Cats sleep for most of the day', id: 'cats'),
]));

// Search by similarity: Document[], highest cosine similarity first
$results = $vectorStore->similaritySearch(
    $embedder->embedText('What programming language runs on servers?'),
    limit: 1,
);
echo $results[0]->content;
```

### VectorStoreInterface

```php
interface VectorStoreInterface
{
    /** Add a single document (it must have an embedding). */
    public function addDocument(Document $document): void;

    /** @param Document[] $documents */
    public function addDocuments(array $documents): void;

    /** @return Document[] Ranked by similarity, highest first */
    public function similaritySearch(array $embedding, int $limit = 10, float $threshold = 0.0): array;

    /** @param string[] $ids */
    public function deleteByIds(array $ids): void;

    public function deleteBySource(string $sourceType, string $sourceName): void;
}
```

## Embedding Providers

### OllamaEmbeddingProvider

Uses Ollama's local embedding models through `/api/embeddings`:

```php
use CarmeloSantana\PHPAgents\Embedding\OllamaEmbeddingProvider;

$embedder = new OllamaEmbeddingProvider(
    modelName: 'nomic-embed-text',
    baseUrl: 'http://localhost:11434',
);

$vector = $embedder->embedText('Hello, world!');
// float[] — the embedding vector
```

### OpenAIEmbeddingProvider

Uses OpenAI's embedding API:

```php
use CarmeloSantana\PHPAgents\Embedding\OpenAIEmbeddingProvider;

$embedder = new OpenAIEmbeddingProvider(
    modelName: 'text-embedding-3-small',
    apiKey: getenv('OPENAI_API_KEY'),
);

$vector = $embedder->embedText('Hello, world!');
```

Both send their requests with the [request limits](PROVIDERS.md#request-limits) (an idle timeout of 60 s) and take an optional `httpClient`.

### EmbeddingProviderInterface

```php
interface EmbeddingProviderInterface
{
    /** @return float[] */
    public function embedText(string $text): array;

    /** Returns the document with its embedding set. */
    public function embedDocument(Document $document): Document;

    /** @param Document[] $documents @return Document[] */
    public function embedDocuments(array $documents): array;

    public function model(): string;

    public function dimensions(): int;
}
```

## Using with Agents

Vector stores and embedding providers are framework primitives. Your application decides how to expose them to agents — for example, by building a custom toolkit that wraps vector store operations as agent-facing tools.

For persistent storage, implement `VectorStoreInterface` over a vector database. php-agents ships no database client; `hkulekci/qdrant`, for example, is a separate Qdrant client you would wrap yourself.
