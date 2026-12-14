<?php

namespace Tests\Unit\Providers;

use App\Services\Providers\JsonArrayStream;
use PHPUnit\Framework\TestCase;

class JsonArrayStreamTest extends TestCase
{
    private function parse(string $json, int $chunk): array
    {
        $fh = fopen('php://memory', 'w+b');
        fwrite($fh, $json);
        rewind($fh);

        return iterator_to_array(JsonArrayStream::objects($fh, $chunk), false);
    }

    public function test_objects_are_read_one_by_one_across_any_chunk_boundary(): void
    {
        $data = [
            ['stream_id' => 1, 'name' => 'Brace } and { inside', 'x' => ['nested' => [1, 2]]],
            ['stream_id' => 2, 'name' => "Quote \" and backslash \\ and \u{00e9}"],
            ['stream_id' => 3, 'name' => '[array] chars', 'empty' => []],
        ];
        $json = "  \n".json_encode($data, JSON_UNESCAPED_UNICODE)."\n";
        foreach ([1, 2, 3, 7, 64, 65536] as $chunk) {
            $this->assertSame($data, $this->parse($json, $chunk), "chunk size {$chunk}");
        }
    }

    public function test_empty_and_non_array_documents_yield_nothing(): void
    {
        $this->assertSame([], $this->parse('[]', 4));
        $this->assertSame([], $this->parse('{"user_info":{"auth":0}}', 4));
        $this->assertSame([], $this->parse('', 4));
    }
}
