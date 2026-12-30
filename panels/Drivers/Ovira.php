<?php

class OviraPanelDriver extends BasePanelDriver
{
    public function create(array $vars)
    {
        $usernameC = $vars['usernameC'];
        $Get_Data_Panel = $vars['Get_Data_Panel'];
        $data_limit = $vars['data_limit'];
        $expire = $vars['expire'];
        $Get_Data_Product = $vars['Get_Data_Product'];
        $note = $vars['note'];
        $Output = $vars['Output'];
        $invoice = $vars['invoice'];
        $domainhosts = $vars['domainhosts'];
        if (!ovira_valid_name($usernameC)) {
            return array(
                'status' => 'Unsuccessful',
                'msg' => 'Ovira usernames are 2-48 English letters, digits, dot, dash, underscore or @, starting with a letter or digit.'
            );
        }
        $ConnectToPanel = adduser_ovira($Get_Data_Panel['name_panel'], $data_limit, $usernameC, $expire, $Get_Data_Product['name_product'], $note, intval($Get_Data_Product['limit_ip'] ?? 0));
        if (!empty($ConnectToPanel['error'])) {
            return array(
                'status' => 'Unsuccessful',
                'msg' => ovira_error_msg($ConnectToPanel)
            );
        }
        $data_Output = json_decode($ConnectToPanel['body'] ?? '', true);
        if (!is_array($data_Output)) {
            return $this->invalidPanelResponse($ConnectToPanel);
        }
        if (ovira_failed($ConnectToPanel) || !isset($data_Output['name'])) {
            return array(
                'status' => 'Unsuccessful',
                'msg' => ovira_error_msg($ConnectToPanel)
            );
        }
        $Output['status'] = 'successful';
        $Output['username'] = $data_Output['name'];
        $Output['subscription_url'] = $invoice != false ? "https://$domainhosts/sub/" . $invoice['id_invoice'] : $data_Output['subUrl'];
        $Output['configs'] = ($Get_Data_Panel['config'] ?? '') == "onconfig" ? links_ovira($data_Output['subUrl']) : [];
        return $Output;
    }

    public function read(array $vars)
    {
        $username = $vars['username'];
        $Get_Data_Panel = $vars['Get_Data_Panel'];
        $invoice = $vars['invoice'];
        $domainhosts = $vars['domainhosts'];
        $UsernameData = getuser_ovira($username, $Get_Data_Panel['name_panel']);
        if ($UsernameData['user'] === null) {
            return array(
                'status' => 'Unsuccessful',
                'msg' => ovira_error_msg($UsernameData)
            );
        }
        $user = $UsernameData['user'];
        if (!empty($user['online'])) {
            $online_at = "online";
        } elseif (!empty($user['lastOnlineAt'])) {
            $online_at = gmdate('Y-m-d H:i:s', $user['lastOnlineAt']);
        } else {
            $online_at = null;
        }
        return array(
            'status' => status_ovira($user),
            'username' => $user['name'],
            'data_limit' => (int) $user['trafficLimit'],
            'on_hold' => !empty($user['pending']),
            'expire' => !empty($user['pending']) ? 0 : (int) $user['expireAt'],
            'online_at' => $online_at,
            'used_traffic' => (int) $user['usedUp'] + (int) $user['usedDown'],
            'links' => ($Get_Data_Panel['config'] ?? '') == "onconfig" || $invoice != false ? links_ovira($user['subUrl']) : [],
            'subscription_url' => $invoice != false ? "https://$domainhosts/sub/" . $invoice['id_invoice'] : $user['subUrl'],
            'sub_updated_at' => null,
            'sub_last_user_agent' => null,
            'uuid' => null,
            'data_limit_reset' => reset_strategy_ovira($user['resetStrategy'] ?? '')
        );
    }

    public function revokeSub(array $vars)
    {
        $username = $vars['username'];
        $name_panel = $vars['name_panel'];
        $revoke_sub = action_ovira($name_panel, $username, 'rotate-sub');
        if (ovira_failed($revoke_sub)) {
            return array(
                'status' => 'Unsuccessful',
                'msg' => ovira_error_msg($revoke_sub)
            );
        }
        $Data_User = $this->DataUser($name_panel, $username);
        return array(
            'status' => 'successful',
            'configs' => $Data_User['links'] ?? [],
            'subscription_url' => $Data_User['subscription_url'] ?? (json_decode($revoke_sub['body'], true)['subUrl'] ?? '')
        );
    }

    public function remove(array $vars)
    {
        $Get_Data_Panel = $vars['Get_Data_Panel'];
        $username = $vars['username'];
        $remove = removeuser_ovira($Get_Data_Panel['name_panel'], $username);
        if (ovira_failed($remove)) {
            return array(
                'status' => 'Unsuccessful',
                'msg' => ovira_error_msg($remove)
            );
        }
        return array(
            'status' => 'successful',
            'username' => $username,
        );
    }

    public function modify(array $vars)
    {
        $name_panel = $vars['name_panel'];
        $username = $vars['username'];
        $config = $vars['config'];
        $modify = Modifyuser_ovira($name_panel, $username, $config);
        if (ovira_failed($modify)) {
            return array(
                'status' => false,
                'msg' => ovira_error_msg($modify)
            );
        }
        return array(
            'status' => true,
            'data' => json_decode($modify['body'], true)
        );
    }

    public function changeStatus(array $vars)
    {
        $username = $vars['username'];
        $name_panel = $vars['name_panel'];
        $DataUserOut = $vars['DataUserOut'];
        $change = action_ovira($name_panel, $username, $DataUserOut['status'] == "active" ? 'disable' : 'enable');
        if (ovira_failed($change)) {
            return array(
                'status' => 'Unsuccessful',
                'msg' => ovira_error_msg($change)
            );
        }
        return array(
            'status' => 'successful',
            'msg' => null
        );
    }

    public function resetUsage(array $vars)
    {
        $username = $vars['username'];
        $panel = $vars['panel'];
        $reset = action_ovira($panel['name_panel'], $username, 'reset');
        if (ovira_failed($reset)) {
            return array(
                'status' => false,
                'msg' => 'error  : ' . ovira_error_msg($reset)
            );
        }
        return array(
            'status' => true,
            'msg' => 'successful'
        );
    }

    public function extendService(array $vars)
    {
        $data_limit_new = $vars['data_limit_new'];
        $time_new = $vars['time_new'];
        $username = $vars['username'];
        $panel = $vars['panel'];
        $data = array(
            'enabled' => true,
            'trafficLimit' => (int) $data_limit_new,
            'expireAt' => (int) $time_new,
            'expireAfterDays' => 0,
        );
        $product = $vars['product'] ?? null;
        if (is_array($product)) {
            $data['maxDevices'] = max(0, intval($product['limit_ip'] ?? 0));
        }
        return $this->applyModify($username, $panel['name_panel'], $data);
    }

    public function extraVolume(array $vars)
    {
        $new_limit = $vars['new_limit'];
        $username_account = $vars['username_account'];
        $panel = $vars['panel'];
        $data = array(
            'trafficLimit' => (int) $new_limit,
        );
        return $this->applyModify($username_account, $panel['name_panel'], $data);
    }

    public function extraTime(array $vars)
    {
        $new_limit = $vars['new_limit'];
        $username_account = $vars['username_account'];
        $panel = $vars['panel'];
        $data = array(
            'expireAt' => (int) $new_limit,
            'expireAfterDays' => 0,
        );
        return $this->applyModify($username_account, $panel['name_panel'], $data);
    }
}
