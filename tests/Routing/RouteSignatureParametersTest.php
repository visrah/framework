<?php

namespace Illuminate\Tests\Routing;

use Illuminate\Contracts\Routing\UrlRoutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\RouteSignatureParameters;
use Laravel\SerializableClosure\SerializableClosure;
use PHPUnit\Framework\TestCase;
use ReflectionParameter;

class RouteSignatureParametersTest extends TestCase
{
    public function test_it_can_extract_the_route_action_signature_parameters()
    {
        $callable = function (SignatureParametersUser $user) {
            return $user;
        };

        $action = ['uses' => serialize(
            new SerializableClosure($callable)
        )];

        $parameters = RouteSignatureParameters::fromAction($action);

        $this->assertContainsOnlyInstancesOf(ReflectionParameter::class, $parameters);
        $this->assertSame('user', $parameters[0]->getName());
    }

    public function test_controller_signature_parameters_are_filtered_per_condition()
    {
        $action = ['uses' => SignatureParametersController::class.'@show'];

        foreach ([1, 2] as $pass) {
            $this->assertSame(['user', 'suit', 'id'], array_map(
                fn (ReflectionParameter $parameter) => $parameter->getName(), RouteSignatureParameters::fromAction($action)
            ));

            $this->assertSame([0 => 'user'], array_map(
                fn (ReflectionParameter $parameter) => $parameter->getName(),
                RouteSignatureParameters::fromAction($action, ['subClass' => UrlRoutable::class])
            ));

            $this->assertSame([1 => 'suit'], array_map(
                fn (ReflectionParameter $parameter) => $parameter->getName(),
                RouteSignatureParameters::fromAction($action, ['backedEnum' => true])
            ));

            $this->assertSame([], RouteSignatureParameters::fromAction($action, ['subClass' => SignatureParametersSuit::class]));
        }
    }
}

class SignatureParametersController
{
    public function show(SignatureParametersUser $user, SignatureParametersSuit $suit, string $id)
    {
        //
    }
}

enum SignatureParametersSuit: string
{
    case Hearts = 'hearts';
}

class SignatureParametersUser extends Model
{
    //
}
