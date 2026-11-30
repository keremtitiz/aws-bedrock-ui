// CSP satır içi script'e izin vermediği için Swagger UI burada başlatılıyor.
window.ui = SwaggerUIBundle({
  url: "/openapi.json",
  dom_id: "#swagger-ui",
  deepLinking: true,
  validatorUrl: null,
});
