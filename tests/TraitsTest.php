<?php

namespace Bayfront\BonesService\Orm\Tests;

use Bayfront\BonesService\Orm\Exceptions\InvalidFieldException;
use Bayfront\BonesService\Orm\Tests\Fixtures\Users;

class TraitsTest extends OrmTestCase
{

    private Users $users;

    protected function setUp(): void
    {
        parent::setUp();
        $this->users = new Users($this->ormService);
    }

    public function testCastable(): void
    {
        $this->assertSame('{"a":1}', $this->users->cast('jsonEncode', ['a' => 1]));
        $this->assertSame(['a' => 1, 'b' => 2], $this->users->cast('jsonDecode', '{"b":2,"a":1}'));
        $this->assertSame(['5'], $this->users->cast('jsonDecode', '5'));
        $this->assertSame(['null'], $this->users->cast('jsonDecode', 'null'));
        $this->assertSame(['invalid'], $this->users->cast('jsonDecode', 'invalid'));
        $this->assertSame([1, 2], $this->users->cast('jsonDecode', '[1,2]'));
        $this->assertSame(['a' => ['z' => 1, 'y' => 2]], $this->users->cast('jsonDecode', '{"a":{"z":1,"y":2}}'));
        $this->assertSame([], $this->users->cast('jsonDecode', '{}'));
        $this->assertSame([5], $this->users->cast('jsonDecode', 5));
        $this->assertTrue($this->users->cast('boolean', 'true'));
        $this->assertSame(5, $this->users->cast('integer', '5'));
        $this->assertNull($this->users->cast('nullify', ''));
        $this->assertSame('hello-world', $this->users->cast('slug', 'Hello World'));
        $this->assertSame('********', $this->users->cast('censor', 'secret'));
        $this->assertSame(0, $this->users->cast('timestamp', 'invalid'));
    }

    public function testDefineNullableJsonField(): void
    {
        $this->assertSame(['a' => 1, 'b' => 2], $this->users->defineMeta(['b' => 2, 'c' => null, 'a' => 1]));
        $this->assertNull($this->users->defineMeta(['a' => null]));
    }

    public function testDefineNullableJsonFieldInvalidKey(): void
    {
        $this->expectException(InvalidFieldException::class);
        $this->users->defineMeta(['invalid key' => 1]);
    }

    public function testUpdateNullableJsonField(): void
    {

        $user = $this->users->create([
            'name' => 'Alice',
            'email' => 'alice@example.com',
            'meta' => [
                'a' => 1,
                'b' => 2
            ]
        ]);

        $id = $this->id($user);

        $this->assertSame(['a' => 1, 'b' => 2], $this->users->updateMeta($id, []));
        $this->assertSame(['a' => 1, 'c' => 3], $this->users->updateMeta($id, ['b' => null, 'c' => 3]));
        $this->assertNull($this->users->updateMeta($id, ['a' => null, 'b' => null]));

        $updated = $this->users->update($id, ['meta' => ['b' => null, 'c' => 3]]);

        $this->assertSame(['a' => 1, 'c' => 3], $updated->get('meta'));

    }

    public function testHasOmittedFields(): void
    {
        $this->assertTrue($this->users->isOmittedField('email'));
        $this->assertFalse($this->users->isOmittedField('name'));
    }

}
