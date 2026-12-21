<?php
/**
 * Zagros panel driver — fully standalone.
 *
 * Zagros (https://zagrosgm.github.io/zagros-docs/docs/api) speaks the
 * Marzban-compatible "current" API generation, but this driver does NOT
 * extend MarzbanPanelDriver and never calls into Api/Marzban.php: it extends
 * BasePanelDriver directly and routes every operation through the
 * self-contained Zagros API layer in panels/Api/Zagros.php.
 *
 * Only the current generation (version_panel = "0": proxies/inbounds payloads,
 * Unix-second expiry) is implemented — the generation the Zagros documentation
 * prescribes for MirzaBot. Stored panel row: type = "zagros".
 */

// The registry lazy-loads driver files, so the base class and the Zagros API
// layer must be pulled in here for standalone loading.
require_once __DIR__ . '/../BasePanelDriver.php';
require_once __DIR__ . '/../Api/Zagros.php';

class ZagrosPanelDriver extends BasePanelDriver
{
    public function create(array $vars)
    {
        $Get_Data_Panel = $vars['Get_Data_Panel'];
        $data_limit = $vars['data_limit'];
        $usernameC = $vars['usernameC'];
        $expire = $vars['expire'];
        $note = $vars['note'];
        $Get_Data_Product = $vars['Get_Data_Product'];
        $Output = $vars['Output'];
        $invoice = $vars['invoice'];
        $domainhosts = $vars['domainhosts'];
        //create user
        $ConnectToPanel = zagros_add_user($Get_Data_Panel['name_panel'], $data_limit, $usernameC, $expire, $note, $Get_Data_Product['data_limit_reset'], $Get_Data_Product['name_product']);
        if (!empty($ConnectToPanel['status']) && $ConnectToPanel['status'] >= 400) {
            $errBody = json_decode($ConnectToPanel['body'] ?? '', true);
            return array(
                'status' => 'Unsuccessful',
                'msg' => is_array($errBody) && !empty($errBody['detail']) ? $errBody['detail'] : $ConnectToPanel['status']
            );
        }
        if (!empty($ConnectToPanel['error'])) {
            return array(
                'status' => 'Unsuccessful',
                'msg' => $ConnectToPanel['error']
            );
        }
        $data_Output = json_decode($ConnectToPanel['body'], true);
        if (!is_array($data_Output)) {
            return $this->invalidPanelResponse($ConnectToPanel);
        }
        if (!empty($data_Output['detail']) && $data_Output['detail']) {
            $Output['status'] = 'Unsuccessful';
            $Output['msg'] = $data_Output['detail'];
        } else {
            $data_Output['subscription_url'] = absoluteSubscriptionUrl($data_Output['subscription_url'], $Get_Data_Panel['url_panel']);
            if ($invoice != false) {
                $data_Output['subscription_url'] = "https://$domainhosts/sub/" . $invoice['id_invoice'];
            }
            $Output['status'] = 'successful';
            $Output['username'] = $data_Output['username'];
            $Output['subscription_url'] = $data_Output['subscription_url'];
            $Output['configs'] = $data_Output['links'];
        }
        return $Output;
    }

    public function read(array $vars)
    {
        $username = $vars['username'];
        $Get_Data_Panel = $vars['Get_Data_Panel'];
        $Output = $vars['Output'];
        $invoice = $vars['invoice'];
        $domainhosts = $vars['domainhosts'];
        $UsernameData = zagros_get_user($username, $Get_Data_Panel['name_panel']);
        if (!empty($UsernameData['error'])) {
            $Output = array(
                'status' => 'Unsuccessful',
                'msg' => $UsernameData['error']
            );
        } elseif (!empty($UsernameData['status']) && $UsernameData['status'] == 500) {
            $Output = array(
                'status' => 'Unsuccessful',
                'msg' => $UsernameData['status']
            );
        } else {
            $UsernameData = json_decode($UsernameData['body'] ?? '', true);
            if (!is_array($UsernameData) || !empty($UsernameData['detail']) || empty($UsernameData['username'])) {
                return array(
                    'status' => 'Unsuccessful',
                    'msg' => is_array($UsernameData) ? ($UsernameData['detail'] ?? 'Unsuccessful') : 'Unsuccessful'
                );
            }
            $UsernameData['subscription_url'] = absoluteSubscriptionUrl($UsernameData['subscription_url'] ?? '', $Get_Data_Panel['url_panel']);
            if ($invoice != false) {
                $UsernameData['subscription_url'] = "https://$domainhosts/sub/" . $invoice['id_invoice'];
            }
            $Output = array(
                'status' => $UsernameData['status'] ?? 'Unknown',
                'username' => $UsernameData['username'] ?? $username,
                'data_limit' => $UsernameData['data_limit'] ?? null,
                'expire' => $UsernameData['expire'] ?? null,
                'online_at' => $UsernameData['online_at'] ?? null,
                'used_traffic' => $UsernameData['used_traffic'] ?? null,
                'links' => $UsernameData['links'] ?? [],
                'subscription_url' => $UsernameData['subscription_url'] ?? '',
                'sub_updated_at' => $UsernameData['sub_updated_at'] ?? null,
                'sub_last_user_agent' => $UsernameData['sub_last_user_agent'] ?? null,
                'uuid' => $UsernameData['proxies'] ?? null,
                'data_limit_reset' => $UsernameData['data_limit_reset_strategy'] ?? null
            );
        }
        return $Output;
    }

    public function revokeSub(array $vars)
    {
        $username = $vars['username'];
        $name_panel = $vars['name_panel'];
        $Output = $vars['Output'];
        $Get_Data_Panel = $vars['Get_Data_Panel'];
        $revoke_sub = zagros_revoke_sub($username, $name_panel);
        if (isset($revoke_sub['detail']) && $revoke_sub['detail']) {
            $Output = array(
                'status' => 'Unsuccessful',
                'msg' => $revoke_sub['detail']
            );
        } else {
            $Data_User = $this->DataUser($name_panel, $username);
            $Data_User['subscription_url'] = absoluteSubscriptionUrl($Data_User['subscription_url'], $Get_Data_Panel['url_panel']);
            $Output = array(
                'status' => 'successful',
                'configs' => $Data_User['links'],
                'subscription_url' => $Data_User['subscription_url']
            );
        }
        return $Output;
    }

    public function remove(array $vars)
    {
        $Get_Data_Panel = $vars['Get_Data_Panel'];
        $username = $vars['username'];
        $result = zagros_remove_user($Get_Data_Panel['name_panel'], $username);
        if (!empty($result['error'])) {
            return array(
                'status' => 'Unsuccessful',
                'msg' => $result['error']
            );
        }
        if (empty($result['ok'])) {
            $msg = $result['detail'] ?? ($result['status'] ?? 'Unsuccessful');
            if (is_array($msg)) {
                $msg = json_encode($msg, JSON_UNESCAPED_UNICODE);
            }
            return array(
                'status' => 'Unsuccessful',
                'msg' => $msg
            );
        }
        // 2xx: Zagros answers with its own success detail — accept any wording.
        return array(
            'status' => 'successful',
            'username' => $username,
        );
    }

    public function modify(array $vars)
    {
        $Get_Data_Panel = $vars['Get_Data_Panel'];
        $username = $vars['username'];
        $name_panel = $vars['name_panel'];
        $config = $vars['config'];
        $modify = zagros_modify_user($name_panel, $username, $config);
        if (!empty($modify['error'])) {
            return array(
                'status' => false,
                'msg' => $modify['error']
            );
        } elseif (!empty($modify['status']) && $modify['status'] == 500) {
            return array(
                'status' => false,
                'msg' => 'error code : ' . $modify['status']
            );
        }
        $modifycheck = json_decode($modify['body'], true);
        if (!empty($modifycheck['detail'])) {
            return array(
                'status' => false,
                'msg' => $modifycheck['detail']
            );
        }
        return array(
            'status' => true,
            'data' => $modify
        );
    }

    public function changeStatus(array $vars)
    {
        $DataUserOut = $vars['DataUserOut'];
        $username = $vars['username'];
        $name_panel = $vars['name_panel'];
        if ($DataUserOut['status'] == "active") {
            $status = "disabled";
        } else {
            $status = "active";
        }
        $configs = array("status" => $status);
        $this->Modifyuser($username, $name_panel, $configs);
        $Output = array(
            'status' => 'successful',
            'msg' => null
        );
        return $Output;
    }

    public function resetUsage(array $vars)
    {
        $username = $vars['username'];
        $panel = $vars['panel'];
        $reset = zagros_reset_usage($username, $panel['name_panel']);
        if (!empty($reset['status']) && $reset['status'] != 200) {
            return array(
                'status' => false,
                'msg' => 'error code : ' . $reset['status']
            );
        } elseif (!empty($reset['error'])) {
            return array(
                'status' => false,
                'msg' => 'error  : ' . $reset['error']
            );
        }
        $reset = json_decode($reset['body'], true);
        if (!empty($reset['detail'])) {
            return array(
                'status' => false,
                'msg' => $reset['detail']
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
        $inbounds = $vars['inbounds'];
        $invoice = $vars['invoice'];
        $username = $vars['username'];
        $panel = $vars['panel'];
        $data = array(
            'data_limit' => $data_limit_new,
            'expire' => $time_new,
            'inbounds' => $inbounds,
        );
        if ($invoice != false && $invoice['uuid'] != null) {
            $data['proxies'] = json_decode($invoice['uuid'], true);
        }
        return $this->applyModify($username, $panel['name_panel'], $data);
    }

    public function extraVolume(array $vars)
    {
        $new_limit = $vars['new_limit'];
        $inbounds = $vars['inbounds'];
        $invoice = $vars['invoice'];
        $username_account = $vars['username_account'];
        $panel = $vars['panel'];
        $data = array(
            'data_limit' => $new_limit,
            'inbounds' => $inbounds,
        );
        if ($invoice != false && $invoice['uuid'] != null) {
            $data['proxies'] = json_decode($invoice['uuid'], true);
        }
        return $this->applyModify($username_account, $panel['name_panel'], $data);
    }

    public function extraTime(array $vars)
    {
        $new_limit = $vars['new_limit'];
        $inbounds = $vars['inbounds'];
        $invoice = $vars['invoice'];
        $username_account = $vars['username_account'];
        $panel = $vars['panel'];
        $data = array(
            'expire' => $new_limit,
            'inbounds' => $inbounds,
        );
        if ($invoice != false && $invoice['uuid'] != null) {
            $data['proxies'] = json_decode($invoice['uuid'], true);
        }
        return $this->applyModify($username_account, $panel['name_panel'], $data);
    }
}
