<?php

namespace Saola\Core\Support\Methods;

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;
use Saola\Core\Engines\ViewContextManager;
use Saola\Core\View\Services\ViewHelperService;

trait ResponseMethods
{
    public function initResponse()
    {
        return $this;
    }
    /**
     * Tự động trả về view hoặc JSON dựa trên request headers
     * 
     * Kiểm tra các header sau để quyết định trả về JSON:
     * - x-one-response: json
     * - Accept: application/json
     * 
     * @param array $data Dữ liệu để truyền vào view hoặc trả về JSON
     * @param string|null $bladePath Đường dẫn blade (ví dụ: 'users.index'). Nếu null, chỉ trả JSON
     * @param array $options Các tùy chọn:
     *                      - status: HTTP status code (mặc định: 200)
     *                      - headers: Headers bổ sung cho JSON response
     *                      - jsonOptions: Options cho json_encode (mặc định: JSON_UNESCAPED_UNICODE)
     *                      - forceJson: Buộc trả về JSON (mặc định: false)
     *                      - forceView: Buộc trả về view (mặc định: false)
     *                      - includeView: Include view HTML trong JSON response (mặc định: true)
     * @return View|JsonResponse
     */
    public function response(array $data = [], ?string $bladePath = null, array $options = [])
    {
        $request = request();
        $route = $request->route();
        $routeName = $route ? $route->getName() : null;
        // Merge options với giá trị mặc định
        $status = $options['status'] ?? 200;
        $headers = $options['headers'] ?? [];
        $jsonOptions = $options['jsonOptions'] ?? JSON_UNESCAPED_UNICODE;
        $forceJson = $options['forceJson'] ?? false;
        $forceView = $options['forceView'] ?? false;
        $includeView = $options['includeView'] ?? true;

        $wantsJson = $this->wantsJsonResponse($request) && !$forceView;

        // forceView cũng phải bật đường suy view từ route name, nếu không ép
        // trả view mà lại không có view nào để trả.
        if (!$bladePath && !$forceJson && (!$wantsJson || $forceView) && $routeName) {
            $bladeConfig = app(ViewContextManager::class)->routeToViewPathConfig($this->context, $routeName);
            // $bladePath = $bladeConfig['shortcut'] ?? null;
            if ($bladeConfig && ($bladeConfig['contextView'] ?? null)) {
                $bladePath = '@RAW:' . ($bladeConfig['contextView'] ?? null);
            }
        }


        // `forceView` được tài liệu hoá từ đầu nhưng KHÔNG có nhánh nào đọc —
        // ép trả view là bất khả thi. Nó phải thắng cả header lẫn nhánh
        // "không tìm được view thì trả JSON" ngay dưới đây.
        //
        // Nhánh `!$bladePath` đó cũng là chỗ dễ mất dấu khi debug: route sai tên
        // hoặc thiếu file blade sẽ trả JSON cho cả trình duyệt thay vì báo lỗi.
        $wantsJson = !$forceView && (
            $wantsJson ||
            !$bladePath || $forceJson
        );
        if ($forceView && !$bladePath) {
            throw new \RuntimeException(
                'response(forceView: true) nhưng không resolve được view cho route '
                . ($routeName ?? '(không tên)') . '.'
            );
        }
        if ($wantsJson) {
            return $this->jsonResponse($data, $status, $headers, $jsonOptions, $bladePath, [
                ...$options,
                'includeView' => $includeView,
            ]);
        }

        return $this->renderResponse($bladePath, $data);
    }

    /**
     * Render view response
     * 
     * @param string $bladePath Đường dẫn blade
     * @param array $data Dữ liệu truyền vào view
     * @return View
     */
    protected function renderResponse(string $bladePath, array $data = []): View
    {
        // Nếu có method render() từ ViewMethods trait, sử dụng nó
        if (method_exists($this, 'getBladeViewRenderConfig')) {
            $config = $this->getBladeViewRenderConfig($bladePath);
            $bladePath = $config['view'];
            $method = $config['method'];
            if (method_exists($this, $method)) {
                return $this->$method($bladePath, $data);
            }
            return $this->render($bladePath, $data);
        }

        // Fallback: sử dụng view() helper
        return $this->render($bladePath, $data);
    }

    /**
     * Phong bì page-data JSON.
     *
     * Body CHỈ có `data`, `view` (khoá registry của view cần render, nếu có) và
     * `auth`. Không khoá nào khác. Metadata đi bằng header:
     *
     * - `X-Saola-Envelope: 1`               body là phong bì này;
     * - `X-Saola-View-Revision: <rev>`      client lệch thì tự GET
     *                                       `/_saola/context/{context}`;
     * - `X-Saola-Language-Revision: <held>` chỉ khi client thiếu catalog; cùng
     *                                       dạng header `X-Saola-Language`, client
     *                                       tải từ điển qua endpoint dictionary.
     *
     * Client cũ (không gửi `X-Saola-Client: 2`) vẫn nhận phong bì cũ có
     * `viewContext`/`i18n` trong body.
     * @deprecated nhánh cũ — xoá ở minor kế tiếp, khi mọi tab đã chạy client mới.
     */
    protected function jsonResponse(
        array $data,
        int $status = 200,
        array $headers = [],
        int $jsonOptions = JSON_UNESCAPED_UNICODE,
        ?string $bladePath = null,
        array $options = [],
    ): JsonResponse
    {
        $request = request();
        $legacy = $request->header('X-Saola-Client') !== '2';
        $responseData = ['data' => $data];

        if ($bladePath) {
            try {
                if (method_exists($this, 'resolveViewPath')) {
                    $bladePath = $this->resolveViewPath($bladePath);
                }

                // `view` là KHOÁ REGISTRY cho client, không phải HTML.
                //
                // Khi theme đang bật, đường dẫn vừa dựng mang tiền tố theme kể
                // cả với view theme không đè — SSR vẫn render được nhờ
                // ThemeAwareViewFinder, nhưng registry JS chỉ có khoá của view
                // đã compile. Chuẩn hoá y như nhánh SSR boot và bảng route.
                $responseData['view'] = app(ViewContextManager::class)
                    ->resolveClientViewKey($bladePath);
            } catch (\Throwable $e) {
                // Lỗi ở server, không lộ thông điệp exception ra client.
                report($e);
            }
        }

        $clientRevision = $request->header('X-Saola-View-Revision');
        $syncRequested = (bool) ($options['syncViewContext'] ?? ($clientRevision !== null));
        $context = $options['viewContext']
            ?? ($this->context ?? null)
            ?? $request->attributes->get('spa_scope');

        if ($syncRequested && is_string($context) && $context !== '') {
            $helper = app(ViewHelperService::class);
            $revision = app(ViewContextManager::class)->getContextViewRevision($context);
            $changed = !is_string($clientRevision) || !hash_equals($revision, $clientRevision);
            $routeName = $request->route()?->getName();
            $needsView = ($options['includeView'] ?? true) && !$bladePath;
            $component = ($needsView || ($legacy && $changed)) && $routeName
                ? $helper->resolveRouteComponent($context, $routeName)
                : null;

            if ($needsView && $component) {
                $responseData['view'] = $component;
            }

            if ($legacy && $changed) {
                $state = $helper->exportViewContext($context);
                $responseData['viewContext'] = [
                    'context' => $context,
                    'views' => $state['views'],
                    'revision' => $revision,
                    'changed' => true,
                    'component' => $component,
                    'sharedData' => $state['sharedData'],
                    'systemData' => $state['systemData'],
                    'routes' => $state['routes'],
                    'links' => $state['links'],
                    'contexts' => $state['contexts'],
                    'primary' => $state['primary'],
                ];
            } elseif ($legacy && !isset($responseData['view'])) {
                // Client cũ nhận dạng phong bì qua `view`/`viewContext`.
                $responseData['viewContext'] = ['context' => $context, 'revision' => $revision, 'changed' => false];
            }

            $headers['X-Saola-View-Revision'] = $revision;
        }

        // Catalog chỉ được dựng khi trình duyệt thiếu (closure nhận header
        // X-Saola-Language). Client mới chỉ nhận revision qua header rồi tự tải.
        // ponytail: catalog thiếu vẫn bị dựng một lần rồi bỏ; tách hàm chỉ tính
        // revision khi nhánh legacy bị xoá.
        if ($request->attributes->has('saola.i18n')) {
            $held = $request->header('X-Saola-Language');
            $i18n = \Saola\Core\Language\ClientCatalogs::withoutHeld(value($request->attributes->get('saola.i18n'), $held), $held);
            if (!empty($i18n['catalogs'])) {
                if ($legacy) {
                    $responseData['i18n'] = $i18n;
                } else {
                    $headers['X-Saola-Language-Revision'] = implode(';', [
                        $i18n['scope'],
                        ...array_map(fn ($code, $catalog) => $code . '=' . (int) ($catalog['revision'] ?? 0), array_keys($i18n['catalogs']), $i18n['catalogs']),
                    ]);
                }
            }
        }

        $responseData['auth'] = app(\Saola\Core\Services\ClientAuth::class)->export($request);

        $mergedHeaders = array_merge([
            'Content-Type' => 'application/json; charset=utf-8',
            'X-Saola-Envelope' => '1',
        ], $headers);

        return response()->json($responseData, $status, $mergedHeaders, $jsonOptions);
    }
    /**
     * Kiểm tra request có muốn nhận JSON response không
     * 
     * @param Request $request
     * @return bool
     */
    public function wantsJsonResponse(Request $request): bool
    {
        if (method_exists($request, 'wantsJson') && $request->wantsJson()) {
            return true;
        }
        // Kiểm tra header x-one-response (case-insensitive)
        $oneResponse = $this->getHeaderCaseInsensitive($request, 'x-one-response');
        if ($oneResponse && strtolower(trim($oneResponse)) === 'json') {
            return true;
        }
        // Kiểm tra header x-sao-response (case-insensitive)
        $saoResponse = $this->getHeaderCaseInsensitive($request, 'x-sao-response');
        if ($saoResponse && strtolower(trim($saoResponse)) === 'json') {
            return true;
        }


        return false;
    }

    /**
     * Lấy header value không phân biệt hoa/thường
     * 
     * Hỗ trợ các cách viết:
     * - x-one-response, X-One-Response, X-ONE-RESPONSE
     * - accept, Accept, ACCEPT
     * 
     * @param Request $request
     * @param string $headerName Tên header (có thể viết thường)
     * @param mixed $default Giá trị mặc định nếu không tìm thấy
     * @return mixed|null
     */
    protected function getHeaderCaseInsensitive(Request $request, string $headerName, $default = null)
    {
        // Thử lấy header với tên gốc
        $value = $request->header($headerName);
        if ($value !== null) {
            return $value;
        }

        // Nếu không tìm thấy, thử các biến thể viết hoa
        // Laravel's header() method thường case-sensitive với một số header
        // Nên ta cần kiểm tra tất cả headers và so sánh case-insensitive

        // Lấy tất cả headers từ request
        $allHeaders = $request->headers->all();
        $headerNameLower = strtolower($headerName);

        // Tìm header không phân biệt hoa/thường
        foreach ($allHeaders as $key => $values) {
            if (strtolower($key) === $headerNameLower) {
                // Lấy giá trị đầu tiên nếu là array
                return is_array($values) && count($values) > 0 ? $values[0] : $values;
            }
        }

        return $default;
    }

    /**
     * Trả về response với data và blade path
     * Tự động quyết định view hay JSON
     * 
     * @param Request $request
     * @param array $data
     * @param string|null $bladePath
     * @return View|JsonResponse
     */
    public function autoResponse(array $data = [], ?string $bladePath = null)
    {
        return $this->response($data, $bladePath);
    }
}
