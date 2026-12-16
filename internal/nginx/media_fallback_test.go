package nginx

import (
	"os"
	"path/filepath"
	"strings"
	"testing"

	"qoliber/magebox/internal/config"
)

func TestGenerate_MediaFallback(t *testing.T) {
	tests := []struct {
		name       string
		fallback   *config.MediaFallbackConfig
		wantBlock  bool
		wantScript bool
	}{
		{name: "off", fallback: nil},
		{name: "on", fallback: &config.MediaFallbackConfig{URL: "https://www.example.com/"}, wantBlock: true, wantScript: true},
		{name: "empty url", fallback: &config.MediaFallbackConfig{}},
	}

	for _, tt := range tests {
		t.Run(tt.name, func(t *testing.T) {
			g, tmpDir := setupTestGenerator(t)
			cfg := &config.Config{
				Name:          "mystore",
				Domains:       []config.Domain{{Host: "mystore.test", Root: "pub"}},
				PHP:           "8.2",
				MediaFallback: tt.fallback,
			}
			if err := g.Generate(cfg, filepath.Join(tmpDir, "mystore")); err != nil {
				t.Fatalf("Generate: %v", err)
			}

			content, err := os.ReadFile(filepath.Join(g.vhostsDir, "mystore-mystore.test.conf"))
			if err != nil {
				t.Fatal(err)
			}
			vhost := string(content)

			hasBlock := strings.Contains(vhost, "location = /get.php")
			if hasBlock != tt.wantBlock {
				t.Fatalf("get.php location present = %v, want %v", hasBlock, tt.wantBlock)
			}
			if tt.wantBlock {
				for _, want := range []string{
					`fastcgi_param MAGEBOX_MEDIA_FALLBACK "https://www.example.com";`,
					"auto_prepend_file=" + g.MediaFallbackScriptPath(),
				} {
					if !strings.Contains(vhost, want) {
						t.Errorf("vhost missing %q", want)
					}
				}
			}

			_, err = os.Stat(g.MediaFallbackScriptPath())
			if (err == nil) != tt.wantScript {
				t.Errorf("script written = %v, want %v", err == nil, tt.wantScript)
			}
		})
	}
}
