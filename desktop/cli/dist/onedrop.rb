# The Homebrew formula for the `onedrop` command (WT-001), a template for the onedrop-io/homebrew-tap repository
# (Formula/onedrop.rb): brew install onedrop-io/tap/onedrop.
# formula.sh fills in VERSION and each archive's SHA256 (the onedrop-<target>.tar.gz files on the desktop-v<version>
# release), and the desktop workflow pushes the result to the tap on each release.
class Onedrop < Formula
  desc "A full-stack address for every git worktree, on this computer or on OneDrop"
  homepage "https://onedrop.io"
  version "VERSION"

  base = "https://github.com/onedrop-io/onedrop/releases/download/desktop-v#{version}"

  on_macos do
    on_arm do
      url "#{base}/onedrop-aarch64-apple-darwin.tar.gz"
      sha256 "SHA256_AARCH64_APPLE_DARWIN"
    end
    on_intel do
      url "#{base}/onedrop-x86_64-apple-darwin.tar.gz"
      sha256 "SHA256_X86_64_APPLE_DARWIN"
    end
  end

  on_linux do
    on_intel do
      url "#{base}/onedrop-x86_64-unknown-linux-gnu.tar.gz"
      sha256 "SHA256_X86_64_UNKNOWN_LINUX_GNU"
    end
  end

  def install
    bin.install "onedrop"
  end

  service do
    run [opt_bin/"onedrop", "daemon"]
    keep_alive true
    log_path var/"log/onedrop.log"
    error_log_path var/"log/onedrop.log"
  end

  test do
    assert_match version.to_s, shell_output("#{bin}/onedrop --version")
  end
end
