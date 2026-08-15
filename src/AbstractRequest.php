<?php

namespace YG\Phalcon\Cqrs;

use Phalcon\Di;
use Phalcon\Http\RequestInterface;
use ReflectionClass;
use ReflectionProperty;

abstract class AbstractRequest
{
    static private function newInstance(array $data, array $columnMap = []): self
    {
        $reflection = new ReflectionClass(get_called_class());
        $constructorMethod = $reflection->getConstructor();

        $args = [];
        if ($constructorMethod)
        {
            foreach ($constructorMethod->getParameters() as $parameter)
            {
                $name = array_key_exists($parameter->name, $columnMap)
                    ? $columnMap[$parameter->name]
                    : $parameter->name;

                $value = $data[$name] ?? null;

                if ($value === null)
                {
                    $value = $parameter->isDefaultValueAvailable()
                        ? $parameter->getDefaultValue()
                        : null;
                }

                if ($value === null and $parameter->allowsNull())
                {
                    $args[$name] = null;
                    continue;
                }

                $parameterTypeName = $parameter->getType()->getName() ?? null;
                switch ($parameterTypeName)
                {
                    case 'bool':
                        settype($value, 'bool');
                        break;
                    case 'int':
                        settype($value, 'int');
                        break;
                    case 'float':
                        settype($value, 'float');
                        break;
                    case 'array':
                        settype($value, 'array');
                        break;
                    case 'string':
                        settype($value, 'string');
                        $value = static::sanitizeStringValue($value);
                        break;
                }

                $args[$name] = $value;
            }
        }

        return $reflection->newInstanceArgs($args);
    }

    final static public function create(array $data = [], array $columnMap = []): self
    {
        $instance = self::newInstance($data, $columnMap);
        $instance->assign($data, $columnMap);
        return $instance;
    }

    public function assign(array $data, array $columnMap = [])
    {
        $reflection = new ReflectionClass($this);
        $properties = $reflection->getProperties(ReflectionProperty::IS_PUBLIC | ReflectionProperty::IS_PROTECTED);

        foreach ($properties as $property)
        {
            $propertyName = $property->name;
            $propertyTypeName = null;
            $allowsNull = true;
            $isBuiltinPropertyType = true;

            if ($property->getType() != null)
            {
                $isBuiltinPropertyType = $property->getType()->isBuiltin();
                $propertyTypeName = $property->getType()->getName();
                $allowsNull = $property->getType()->allowsNull();
            }

            $fieldName = array_key_exists($propertyName, $columnMap)
                ? $columnMap[$propertyName]
                : $propertyName;

            if (!array_key_exists($fieldName, $data))
            {
                if (!$property->isPublic())
                    $property->setAccessible(true);

                if ($property->isInitialized($this))
                    continue;

                if (!$isBuiltinPropertyType)
                    $this->setPropertyValueOfUnBuiltin($propertyName, $propertyTypeName, $allowsNull);
                else
                    $this->$propertyName = $allowsNull
                        ? null
                        : $this->getPropertyDefaultValue($propertyTypeName);

                continue;
            }

            $value = $data[$fieldName] ?? null;

            if ($allowsNull and $value === null)
                $value = null;
            else
                $this->setValueTypeByPropertyType($value, $propertyTypeName);

            if ($isBuiltinPropertyType)
                $this->$propertyName = $value;
            else
                $this->setPropertyValueOfUnBuiltin($propertyName, $propertyTypeName, $allowsNull);
        }

        if (method_exists($this, 'afterAssign'))
            $this->afterAssign();
    }

    private function getPropertyDefaultValue(?string $propertyTypeName)
    {
        switch ($propertyTypeName)
        {
            case 'bool':
                $value = false;
                break;
            case 'int':
            case 'float':
                $value = 0;
                break;
            case 'array':
                $value = [];
                break;
            case 'string':
                $value = '';
                break;
            default:
                $value = null;
        }

        return $value;
    }

    private function setValueTypeByPropertyType(&$value, ?string $propertyTypeName): void
    {
        switch ($propertyTypeName)
        {
            case 'bool':
                settype($value, 'bool');
                break;
            case 'int':
                settype($value, 'int');
                break;
            case 'float':
                settype($value, 'float');
                break;
            case 'string':
                settype($value, 'string');
                $value = static::sanitizeStringValue($value);
                break;
            case 'array':
                settype($value, 'array');
                break;
        }
    }

    /**
     * Removes executable JavaScript from string input while preserving ordinary
     * HTML and CSS content. Request classes may override this when a field has
     * a specific sanitization policy.
     */
    protected static function sanitizeStringValue(string $value): string
    {
        // Remove complete script blocks first, including multiline content.
        $value = preg_replace('~<\s*script\b[^>]*>.*?<\s*/\s*script\s*>~is', '', $value);
        // Also remove unmatched opening or closing script tags.
        $value = preg_replace('~<\s*/?\s*script\b[^>]*>~i', '', $value);

        // Event attributes such as onclick, onfocus and onerror execute when
        // unescaped input is later placed in an HTML tag.
        $value = preg_replace(
            '~(?:^|[\s/]+)on[a-z][a-z0-9:_-]*\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'`=<>]+)~i',
            '',
            $value
        );

        // JavaScript URLs are executable in URL-bearing HTML attributes. The
        // callback also catches encoded whitespace, e.g. java&#x0A;script:.
        $value = preg_replace_callback(
            '~(?:^|[\s/]+)(?:href|src|action|formaction|xlink:href)\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'`=<>]+)~i',
            function (array $matches): string {
                $attribute = $matches[0];
                $rawValue = ltrim(substr($attribute, strpos($attribute, '=') + 1));
                $decodedValue = html_entity_decode($rawValue, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $normalizedValue = preg_replace('~[\x00-\x20]+~', '', $decodedValue);
                $normalizedValue = trim($normalizedValue, "\"'");

                return stripos($normalizedValue, 'javascript:') === 0
                    ? ''
                    : $attribute;
            },
            $value
        );

        return $value;
    }

    private function setPropertyValueOfUnBuiltin(string $propertyName, string $propertyTypeName, bool $allowsNull): void
    {
        $unBuiltinValue = null;
        if ($propertyTypeName == 'Phalcon\Http\Request\File')
        {
            /**
             * @var RequestInterface $request
             */
            $request = Di::getDefault()->get('request');
            $files = $request->getUploadedFiles(true, true);
            $unBuiltinValue = $files[$propertyName] ?? null;
        }

        if ($unBuiltinValue != null)
            $this->$propertyName = $unBuiltinValue;
        elseif ($allowsNull)
            $this->$propertyName = null;
    }

    public function getData(): array
    {
        $columnMap = null;
        if (method_exists($this, 'columnMap'))
            $columnMap = $this->columnMap();

        $reflection = new ReflectionClass($this);

        $data = [];
        $properties = $reflection->getProperties(ReflectionProperty::IS_PUBLIC | ReflectionProperty::IS_PROTECTED);

        foreach ($properties as $property)
        {
            //if ($property->getDeclaringClass()->getName() != get_class($this))
            //    continue;

            $propertyName = $property->getName();

            if (!isset($this->$propertyName))
                continue;

            $propertyTypeName = null;
            if ($property->getType() != null)
                $propertyTypeName = $property->getType()->getName();

            $propertyValue = $this->$propertyName ?? null;

            switch ($propertyTypeName)
            {
                case 'bool':
                    $propertyValue = $propertyValue ? 1 : 0;
                    break;
            }

            $fieldName = ($columnMap != null and array_key_exists($propertyName, $columnMap))
                ? $columnMap[$propertyName]
                : $propertyName;

            $data[$fieldName] = $propertyValue;
        }
        return $data;
    }

    #region Magic Methods
    public function __get($name)
    {
        $methodName = 'get' . ucfirst($name);
        if (method_exists($this, $methodName))
            return $this->$methodName();

        if (property_exists($this, $name))
            return $this->$name;

        return null;
    }

    public function __set($name, $value)
    {
        $methodName = 'set' . ucfirst($name);
        if (method_exists($this, $methodName))
            $this->$methodName($value);
    }
    #endregion
}
