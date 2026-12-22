<?php

/*
    Use the static method getInstance to get the object.
*/

class session extends Core
{
    const SESSION_STARTED = TRUE;
    const SESSION_NOT_STARTED = FALSE;

    // The state of the session
    private $sessionState = self::SESSION_NOT_STARTED;

    // THE only instance of the class
    private static $instance;

    /**
    *    Returns THE instance of 'Session'.
    *    The session is automatically initialized if it wasn't.
    *
    *    @return    object
    **/

    public static function getInstance()
    {
        if ( !isset(self::$instance))
        {
            self::$instance = new self;
        }

        self::$instance->startSession();

        return self::$instance;
    }


    /**
    *    (Re)starts the session.
    *
    *    @return    bool    TRUE if the session has been initialized, else FALSE.
    **/

    public function startSession()
    {
        if ($this->sessionState == self::SESSION_NOT_STARTED )
        {
            $this->checkIpWhitelist();
            $sessionDir = $this->baseURL()."session/";
            if(!is_dir($sessionDir))
            {
                mkdir($sessionDir);
            }
            ini_set('session.save_path', $sessionDir);
            
            $this->sessionState = session_start([
                'use_strict_mode' => 1,
                'cookie_httponly' => 1,
                'cookie_samesite' => 'Lax',
            ]);
            if ($this->sessionState && !preg_match('/\A[0-9a-f]{64}\z/', $this->outputKey() ?? ''))
            {
                $this->resetFormKey();
            }
        }

        return $this->sessionState;
    }

    protected function checkIpWhitelist()
    {
        $filePath = $this->baseURL().'local/conf/globalConfig.json';
        if(!settingsData::exists($filePath))
        {
            return true;
        }

        $globalConfig = settingsData::read($filePath, 'globalConfig');
        $whitelist = $globalConfig['ipWhitelist'] ?? '';
        if($whitelist === '')
        {
            return true;
        }

        $remoteAddress = $_SERVER['REMOTE_ADDR'] ?? null;
        if(!is_string($remoteAddress) || filter_var($remoteAddress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false)
        {
            http_response_code(403);
            die('Forbidden');
        }

        $yourIp = explode(".", $remoteAddress);
        $ips = explode(",", $whitelist);
        foreach($ips as $ip)
        {
            $sections = explode(".", $ip);
            if(count($sections) !== 4)
            {
                continue;
            }

            $match = true;
            for($i = 0; $i < 4; $i++)
            {
                if($sections[$i] === "*" || $sections[$i] === $yourIp[$i])
                {
                    continue;
                }
                $match = false;
                break;
            }

            if($match)
            {
                return true;
            }
        }

        http_response_code(403);
        die('Forbidden');
    }


    /**
    *    Stores datas in the session.
    *    Example: $instance->foo = 'bar';
    *
    *    @param    name    Name of the datas.
    *    @param    value    Your datas.
    *    @return    void
    **/

    public function __set( $name , $value )
    {
        $_SESSION[$name] = $value;
    }


    /**
    *    Gets datas from the session.
    *    Example: echo $instance->foo;
    *
    *    @param    name    Name of the datas to get.
    *    @return    mixed    Datas stored in session.
    **/

    public function __get( $name )
    {
        if ( isset($_SESSION[$name]))
        {
            return $_SESSION[$name];
        }
    }


    public function __isset( $name )
    {
        return isset($_SESSION[$name]);
    }


    public function __unset( $name )
    {
        unset( $_SESSION[$name] );
    }


    /**
    *    Destroys the current session.
    *
    *    @return    bool    TRUE is session has been deleted, else FALSE.
    **/

    public function destroy()
    {
        if ( $this->sessionState == self::SESSION_STARTED )
        {
            $this->sessionState = !session_destroy();
            unset( $_SESSION );

            return !$this->sessionState;
        }

        return FALSE;
    }

    public function resetFormKey()
    {
        $this->__set("form_key", bin2hex(random_bytes(32)));
    }

    public function outputKey()
    {
        if($this->__isset("form_key"))
        {
            return $this->__get("form_key");
        }
        return null;
    }

    public function outputFormKey()
    {
        return "var formKey = \"".$this->outputKey()."\";";
    }

    public function validate()
    {
        $formKey = $_POST["form_key"] ?? $_POST["formKey"] ?? null;
        $expected = $this->outputKey();
        return is_string($formKey) && is_string($expected) && hash_equals($expected, $formKey);
    }

    public function returnCurrentSelectedTheme()
    {
        return $this->returnCurrentSelectedThemeInner(true);
    }

    public function returnCurrentSelectedThemeAjax()
    {
        return $this->returnCurrentSelectedThemeInner(false);
    }

    public function returnCurrentSelectedThemeInner($jsError)
    {
        $baseBaseUrl = $this->baseURL();
        if(settingsData::exists($baseBaseUrl.'local/layout.json'))
        {
            $layout = settingsData::read($baseBaseUrl.'local/layout.json', 'layout');
            $currentSelectedTheme = $layout['currentSelectedTheme'] ?? null;
            if(isset($currentSelectedTheme))
            {
                if(is_dir($baseBaseUrl . 'local/'.$currentSelectedTheme.'/')) {
                    return $currentSelectedTheme;
                } elseif(is_dir($baseBaseUrl . 'local/profiles/'.$currentSelectedTheme.'/')) {
                    return 'profiles/'.$currentSelectedTheme;
                } else {
                    if($jsError)
                    {
                        $this->echoErrorJavaScript("", "Error when getting current selected theme.", 9);
                    }
                    else
                    {
                        echo json_encode(array("error" => 9));
                        exit();
                    }
                }
            }
            else
            {
                if($jsError)
                {
                    $this->echoErrorJavaScript("", "Error when getting current selected theme.", 9);
                }
                else
                {
                    echo json_encode(array("error" => 9));
                    exit();
                }
            }
        }
        else
        {
            if($jsError)
            {
                $this->echoErrorJavaScript("", "Could not find local layout file. Please make sure that local/layout.php is setup correctly.", 7);
            }
            else
            {
                echo json_encode(array("error" => 7));
                exit();
            }
        }
    }
}
