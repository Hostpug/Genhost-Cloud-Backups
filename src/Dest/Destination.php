<?php
declare(strict_types=1);

namespace GenHost\CloudBackup\Dest;

interface Destination
{
    /** Check the login and permissions. Returns a short success message; throws UserError on failure. */
    public function test(): string;

    /** Upload a local file under $remoteName (a plain file name, no path). */
    public function upload(string $localPath, string $remoteName): void;

    /** @return list<array{id:string,name:string,size?:?int}> files in the backup folder (not recursive) */
    public function listFiles(): array;

    /** Download one file returned by listFiles() to $localPath (created or truncated). */
    public function download(string $id, string $localPath): void;

    /** Delete one file returned by listFiles(). */
    public function delete(string $id): void;
}
