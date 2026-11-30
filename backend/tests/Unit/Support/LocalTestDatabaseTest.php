<?php

use Tests\Concerns\LocalTestDatabase;

/*
| The tests drop databases, so they refuse any MongoDB server that is not on
| this machine, in Docker or in CI: never Atlas from backend/.env
| (docs/report/how-to/use-atlas-locally.md).
*/

it('allows the local, Docker and CI servers', function (string $dsn) {
    LocalTestDatabase::assertLocal($dsn);
    expect(true)->toBeTrue();
})->with([
    'CI' => 'mongodb://127.0.0.1:27017/?replicaSet=rs0',
    'Docker' => 'mongodb://mongo:27017/?replicaSet=rs0',
    'localhost' => 'mongodb://localhost',
    'IPv6' => 'mongodb://[::1]:27017',
    'with a user' => 'mongodb://ct:secret@127.0.0.1:27017/?authSource=admin',
]);

it('refuses Atlas and any other remote server', function (string $dsn) {
    expect(fn () => LocalTestDatabase::assertLocal($dsn))->toThrow(RuntimeException::class, 'Refusing to run the tests against MongoDB');
})->with([
    'Atlas (srv)' => 'mongodb+srv://demo:pw@cluster0.abcd.mongodb.net/?retryWrites=true&w=majority',
    'Atlas (seed list)' => 'mongodb://demo:pw@ac-1-shard-00-00.abcd.mongodb.net:27017,ac-1-shard-00-01.abcd.mongodb.net:27017/?ssl=true',
    'a local and a remote member' => 'mongodb://127.0.0.1:27017,db.example.com:27017/?replicaSet=rs0',
    'another machine' => 'mongodb://10.0.0.5:27017',
    'not a connection string' => 'nonsense',
]);

it('never puts the password in the message', function () {
    expect(fn () => LocalTestDatabase::assertLocal('mongodb+srv://demo:hunter2@cluster0.abcd.mongodb.net/'))
        ->toThrow(fn (RuntimeException $e) => expect($e->getMessage())->not->toContain('hunter2')->toContain('cluster0.abcd.mongodb.net'));
});
