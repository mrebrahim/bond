<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * صفحة تقييم العميل (من غير تسجيل دخول) — اللينك بيتبعت مع رسالة "البوست نزل".
 * site_url('dse_studio/rate/p/TOKEN')
 */
class Rate extends App_Controller
{
    public function __construct()
    {
        parent::__construct();
        $this->load->model(DSE_STUDIO_MODULE_NAME . '/dse_ratings_model');
    }

    public function p($token = '')
    {
        $k    = $this->dse_ratings_model;
        $post = $k->post_by_token($token);
        $msg  = null;
        $err  = null;
        if ($post && $this->input->post()) {
            try {
                $k->save_rating($post['id'], (array) $this->input->post('score'), (string) $this->input->post('note'), 'client');
                $msg  = 'شكرًا ليك 🙏 تقييمك وصل للفريق';
                $post = $k->post_by_token($token);
            } catch (Exception $e) {
                $err = $e->getMessage();
            }
        }
        $this->load->view(DSE_STUDIO_MODULE_NAME . '/rate', ['post' => $post, 'token' => $token, 'msg' => $msg, 'err' => $err]);
    }
}
