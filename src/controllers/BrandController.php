<?php
/**
 * @author Semenov Alexander <semenov@skeeks.com>
 * @link http://skeeks.com/
 * @copyright 2010 SkeekS (СкикС)
 * @date 21.09.2015
 */

namespace skeeks\cms\shop\controllers;

use skeeks\cms\base\Controller;
use skeeks\cms\shop\helpers\OwnPages;
use skeeks\cms\shop\models\ShopBrand;
use skeeks\cms\shop\models\ShopCmsContentElement;
use skeeks\cms\shop\models\ShopCollection;
use yii\helpers\ArrayHelper;
use yii\helpers\Url;
use yii\web\NotFoundHttpException;

/**
 * @property ShopBrand $model;
 *
 * @author Semenov Alexander <semenov@skeeks.com>
 */
class BrandController extends Controller
{
    /**
     * @var ShopBrand
     */
    public $_model = false;

    /**
     * @var string
     */
    public $modelClassName = ShopBrand::class;

    /**
     * @var string
     */
    public $editControllerRoute = "shop/admin-shop-brand";


    /**
     * @return bool|ShopBrand
     */
    public function getModel()
    {
        if ($this->_model !== false) {
            return $this->_model;
        }

        if (!$id = \Yii::$app->request->get('id')) {
            $this->_model = null;
            return false;
        }

        $modelClassName = $this->modelClassName;
        $this->_model = $modelClassName::findOne(['id' => $id]);

        return $this->_model;
    }

    /**
     * @param $model
     * @return $this
     */
    public function setModel($model)
    {
        $this->_model = $model;
        return $this;
    }

    public function beforeAction($action)
    {
        if ($this->model && \Yii::$app->cmsToolbar) {
            $controller = \Yii::$app->createController($this->editControllerRoute)[0];
            $adminControllerRoute = [
                '/'.$this->editControllerRoute.'/'.$controller->modelDefaultAction,
                $controller->requestPkParamName => $this->model->{$controller->modelPkAttribute},
            ];

            $urlEditModel = \skeeks\cms\backend\helpers\BackendUrlHelper::createByParams($adminControllerRoute)
                ->enableEmptyLayout()
                ->url;

            \Yii::$app->cmsToolbar->editUrl = $urlEditModel;
        }

        return parent::beforeAction($action);
    }

    /**
     * @return $this|string
     * @throws NotFoundHttpException
     */
    public function actionView()
    {
        if (!$this->model) {
            throw new NotFoundHttpException(\Yii::t('skeeks/cms', 'Страница не найдена: ').\Yii::$app->request->absoluteUrl);
        }
        if (!$this->model->is_active) {
            throw new NotFoundHttpException(\Yii::t('skeeks/cms', 'Страница отключена: ').\Yii::$app->request->absoluteUrl);
        }

        $model = $this->model;

        //TODO: Может быть не сбрасывать GET параметры
        if (Url::isRelative($model->url)) {

            $url = \Yii::$app->request->absoluteUrl;
            if ($pos = strpos($url, '?')) {
                $url = substr($url, 0, $pos);
            }

            if ($model->getUrl(true) != $url) {
                $url = $model->getUrl(true);
                \Yii::$app->response->redirect($url, 301);
                \Yii::$app->end();
            }
        } else {

            if ($urlData = parse_url($model->getUrl(true))) {
                $url = \Yii::$app->request->absoluteUrl;
                if ($pos = strpos($url, '?')) {
                    $url = substr($url, 0, $pos);
                }
                $requestUrlData = parse_url($url);

                if (ArrayHelper::getValue($urlData, 'path') != ArrayHelper::getValue($requestUrlData, 'path')) {
                    $url = $model->getUrl(true);
                    \Yii::$app->response->redirect($url, 301);
                    \Yii::$app->end();
                }
            }
        }


        $this->_initStandartMetaData();

        //Своя страница по шаблону сайта: внутри шапки и подвала, вместо вида темы
        $page = OwnPages::of(OwnPages::BRAND, $this->model);
        if ($page !== null) {
            return $this->render('@skeeks/cms/views/content-element/package-page', ['html' => $page]);
        }

        return $this->render($this->action->id, [
            'model' => $this->model,
        ]);
    }

    /**
     *
     * TODO: Вынести в seo компонент
     *
     * Установка метаданных страницы
     * @return $this
     */
    protected function _initStandartMetaData()
    {
        $model = $this->model;

        //Заголовок
        if (!$title = $model->meta_title) {
            if ($model->seo_h1) {
                $title = $model->seo_h1;
            } else {
                $titleData = [];
                $titleData[] = $model->name;
                if ($model->country_alpha2) {
                    $titleData[] = $model->country->name;
                }

                $title = implode(" ", $titleData) . " — каталог бренда, широкий ассортимент";

            }
        }

        $this->view->title = $title;
        $this->view->registerMetaTag([
            'property' => 'og:title',
            'content'  => $title,
        ], 'og:title');

        //Ключевые слова
        if ($meta_keywords = $model->meta_keywords) {
            $this->view->registerMetaTag([
                "name"    => 'keywords',
                "content" => $meta_keywords,
            ], 'keywords');
        }


        //Описание
        if ($meta_descripption = $model->meta_description) {
            $description = $meta_descripption;
        } elseif ($model->description_short) {
            $description = $model->description_short;
        } else {
            if (isset($model->name)) {
                if ($model->name != $model->seoName) {
                    $description = $model->seoName;
                } else {
                    $description = $model->name;

                    $titleData = [];
                    $titleData[] = $model->name;
                    if ($model->country_alpha2) {
                        $titleData[] = $model->country->name;
                    }

                    $description = implode(" ", $titleData) . " — оригинальные товары бренда в широком ассортименте. Выбирайте подходящие модели по выгодной цене с доставкой.";

                }
            }
        }

        $description = trim(strip_tags($description));

        $this->view->registerMetaTag([
            "name"    => 'description',
            "content" => $description,
        ], 'description');

        $this->view->registerMetaTag([
            'property' => 'og:description',
            'content'  => $description,
        ], 'og:description');

        //Картика
        $imageAbsoluteSrc = null;
        if ($model->logo_image_id) {
            $imageAbsoluteSrc = $model->logo->absoluteSrc;
        }

        if ($imageAbsoluteSrc) {
            $this->view->registerMetaTag([
                'property' => 'og:image',
                'content'  => $imageAbsoluteSrc,
            ], 'og:image');
        }


        $this->view->registerMetaTag([
            'property' => 'og:url',
            'content'  => $model->getUrl(true),
        ], 'og:url');

        $this->view->registerMetaTag([
            'property' => 'og:type',
            'content'  => 'article',
        ], 'og:type');

        return $this;
    }

    public function actionCollections()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_HTML;

        $brandId = (int) \Yii::$app->request->get('brand_id');

        $query = ShopCollection::find()
            ->active()
            ->andWhere([
                'shop_brand_id' => $brandId,
            ])
            ->orderBy(['name' => SORT_ASC]);

        //Если сайт показывает товары только в наличии — только коллекции, где такие товары есть
        if ((int) \Yii::$app->skeeks->site->shopSite->is_show_product_only_quantity) {
            $stockQuery = ShopCmsContentElement::find()
                ->cmsSite()
                ->active()
                ->innerJoinWith('shopProduct as shopProduct', false)
                ->innerJoinWith('shopProduct.collections as collections', false)
                ->andWhere(['collections.shop_brand_id' => $brandId]);

            \Yii::$app->shop->filterByQuantityQuery($stockQuery);
            $stockQuery->groupBy(null)->distinct()->select(['collections.id']);

            $query->andWhere([ShopCollection::tableName().'.id' => $stockQuery]);
        }

        $collections = $query->all();

        if (!$collections) {
            return '<div class="sx-brand-collections-empty">Коллекции не найдены</div>';
        }

        $html = '';

        foreach ($collections as $collection) {
            $html .= \yii\helpers\Html::a(
                \yii\helpers\Html::encode($collection->name),
                $collection->url,
                [
                    'class' => 'sx-brand-collection-link',
                ]
            );
        }

        return $html;
    }
}