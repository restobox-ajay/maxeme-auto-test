<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Security;

use App\Entity\AdminUser;
use App\Maxeme\EventSubscriber\PermissionEnforcementSubscriber;
use App\Maxeme\Security\StaffRole;
use App\Validation\Dto\PasswordChangeRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * #880: everyone signed in can reach their OWN profile (core's /admin/profile) and change their own
 * password there, whatever their shop role; changing it needs the current password; other users'
 * accounts stay Super Admin only.
 */
final class OwnProfileAccessTest extends KernelTestCase
{
    /** @return iterable<string, array{StaffRole}> */
    public static function roles(): iterable
    {
        foreach (StaffRole::cases() as $role) {
            yield $role->value => [$role];
        }
    }

    #[DataProvider('roles')]
    public function testEveryStaffRoleReachesItsOwnProfile(StaffRole $role): void
    {
        self::bootKernel();
        $this->signInAs($role);

        $this->reach('admin_profile', '/admin/profile');
        $this->addToAssertionCount(1);
    }

    public function testOtherUsersAccountsStayClosedToOrdinaryStaff(): void
    {
        self::bootKernel();
        $this->signInAs(StaffRole::Technician);

        $this->expectException(AccessDeniedHttpException::class);
        $this->reach('admin_user_staff_update', '/admin/user/staff/update/1');
    }

    public function testChangingYourPasswordNeedsTheCurrentOne(): void
    {
        self::bootKernel();
        $user = (new AdminUser())->setEmail('staff@example.invalid')->setRoles([StaffRole::Technician->value]);
        $user->setPassword(self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, 'Correct-horse-1'));
        $validator = self::getContainer()->get(ValidatorInterface::class);

        $wrong = PasswordChangeRequest::fieldErrors($validator->validate(new PasswordChangeRequest($user, 'not-my-password', 'Brand-new-pass-9', 'Brand-new-pass-9')));
        self::assertArrayHasKey('current_password', $wrong);

        $right = PasswordChangeRequest::fieldErrors($validator->validate(new PasswordChangeRequest($user, 'Correct-horse-1', 'Brand-new-pass-9', 'Brand-new-pass-9')));
        self::assertSame([], $right);
    }

    private function signInAs(StaffRole $role): void
    {
        $user = (new AdminUser())->setEmail('staff@example.invalid')->setPassword('x')->setRoles([$role->value]);
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($user, 'admin', $user->getRoles()));
    }

    private function reach(string $route, string $path): void
    {
        $request = Request::create($path);
        $request->attributes->set('_route', $route);
        $event = new ControllerEvent(self::$kernel, [new \ArrayObject(), 'count'], $request, HttpKernelInterface::MAIN_REQUEST);

        self::getContainer()->get(PermissionEnforcementSubscriber::class)->onKernelController($event);
    }
}
