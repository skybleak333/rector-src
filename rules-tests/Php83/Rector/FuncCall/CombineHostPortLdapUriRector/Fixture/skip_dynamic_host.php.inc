<?php

namespace Rector\Tests\Php83\Rector\FuncCall\CombineHostPortLdapUriRector\Fixture;

class SkipDynamicHost
{
    public function run($host, $port)
    {
        // works with "ldap.example.com", but "ldap.example.com:389" is not a valid URI
        $ldapconn = ldap_connect($host, $port);

        return ldap_connect("$host", $port);
    }
}
