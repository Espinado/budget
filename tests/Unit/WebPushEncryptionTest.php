<?php

namespace Tests\Unit;

use App\Services\Push\WebPushEncryption;
use PHPUnit\Framework\TestCase;

class WebPushEncryptionTest extends TestCase
{
    public function test_rfc_8291_example_matches_the_published_ciphertext(): void
    {
        $encryption = new WebPushEncryption;
        $plaintext = $encryption->decode('V2hlbiBJIGdyb3cgdXAsIEkgd2FudCB0byBiZSBhIHdhdGVybWVsb24');

        $body = $encryption->encrypt(
            $plaintext,
            'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4',
            'BTBZMqHH6r4Tts7J_aSIgg',
            [
                'salt' => 'DGv6ra1nlYgDCS1FRnbzlw',
                'local_private_key' => 'yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw',
                'local_public_key' => 'BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8',
            ],
        );

        $this->assertSame(
            'DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPT'
            .'pK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN',
            $encryption->encode($body),
        );
    }
}
