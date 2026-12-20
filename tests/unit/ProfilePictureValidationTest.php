<?php

use CodeIgniter\HTTP\Files\UploadedFile;
use CodeIgniter\Test\CIUnitTestCase;

class ProfilePictureValidationTestFile extends UploadedFile
{
    private string $detectedMimeType;

    public function __construct(
        string $path,
        string $originalName,
        ?string $mimeType = null,
        ?int $size = null,
        ?int $error = null,
        ?string $clientPath = null
    ) {
        $this->detectedMimeType = (string) $mimeType;
        parent::__construct($path, $originalName, $mimeType, $size, $error, $clientPath);
    }

    public function isValid(): bool
    {
        return $this->error === UPLOAD_ERR_OK && is_file($this->path);
    }

    public function getMimeType(): string
    {
        return $this->detectedMimeType;
    }
}

class ProfilePictureValidationTestController extends MemberPortal\Controllers\Profile
{
    public function __construct()
    {
    }

    public function pictureErrorForTest(?UploadedFile $file): ?string
    {
        return $this->profilePictureValidationError($file);
    }
}

/**
 * @internal
 */
final class ProfilePictureValidationTest extends CIUnitTestCase
{
    private string $fixturePath;
    private ProfilePictureValidationTestController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixturePath = WRITEPATH . 'profile_picture_validation_test.bin';
        file_put_contents($this->fixturePath, 'test');
        $this->controller = new ProfilePictureValidationTestController();
    }

    protected function tearDown(): void
    {
        if (is_file($this->fixturePath)) {
            unlink($this->fixturePath);
        }
        parent::tearDown();
    }

    public function testNoFileSelectionIsAllowed(): void
    {
        $this->assertNull($this->controller->pictureErrorForTest(null));
        $this->assertNull($this->controller->pictureErrorForTest($this->file('image/jpeg', 1024, UPLOAD_ERR_NO_FILE)));
    }

    public function testIniSizeFailureReturnsSizeMessage(): void
    {
        $error = $this->controller->pictureErrorForTest($this->file('image/jpeg', 1024, UPLOAD_ERR_INI_SIZE));

        $this->assertSame('The file must be 2 MB or smaller.', $error);
    }

    public function testValidFileOverTwoMegabytesReturnsSizeMessage(): void
    {
        $error = $this->controller->pictureErrorForTest($this->file('image/jpeg', (2048 * 1024) + 1));

        $this->assertSame('The file must be 2 MB or smaller.', $error);
    }

    public function testUnsupportedImageMimeReturnsTypeMessage(): void
    {
        foreach (['image/heic', 'image/avif', 'image/webp', 'application/pdf'] as $mimeType) {
            $error = $this->controller->pictureErrorForTest($this->file($mimeType));

            $this->assertSame('The file type is not allowed. Accepted types: JPG, PNG, GIF.', $error, $mimeType);
        }
    }

    public function testAcceptedImageMimeTypesPass(): void
    {
        foreach (['image/jpeg', 'image/jpg', 'image/png', 'image/gif'] as $mimeType) {
            $this->assertNull($this->controller->pictureErrorForTest($this->file($mimeType)), $mimeType);
        }
    }

    public function testPartialUploadReturnsUploadFailureMessage(): void
    {
        $error = $this->controller->pictureErrorForTest($this->file('image/jpeg', 1024, UPLOAD_ERR_PARTIAL));

        $this->assertSame('The file could not be uploaded. Please try again.', $error);
    }

    private function file(string $mimeType, ?int $size = 1024, ?int $error = UPLOAD_ERR_OK): ProfilePictureValidationTestFile
    {
        return new ProfilePictureValidationTestFile($this->fixturePath, 'photo.jpg', $mimeType, $size, $error);
    }
}
