using System;
using System.Security.Cryptography;
using System.Text;
using Microsoft.Win32;

namespace CashRegister
{
    /// <summary>
    /// 设备机器码：取 Windows 安装指纹（注册表 MachineGuid）做 SHA256 指纹。
    /// 特点：同一台电脑终身不变（重装系统才会变），无需管理员权限、无需额外依赖。
    /// 用途：收银机与店铺绑定的唯一设备标识（登录页“绑定店铺”）。
    /// </summary>
    public static class MachineCode
    {
        private static string _cache;

        /// <summary>原始机器码：32 位大写十六进制，作为设备唯一标识传给后端</summary>
        public static string Get()
        {
            if (_cache != null) return _cache;

            string source = ReadMachineGuid();
            if (string.IsNullOrEmpty(source))
                source = Environment.MachineName + "|" + Environment.UserName;  // 读不到注册表时的兜底指纹

            using (var sha = SHA256.Create())
            {
                // 加固定盐，避免原始 MachineGuid 直接外泄
                byte[] hash = sha.ComputeHash(Encoding.UTF8.GetBytes("LISHOUFU-POS$" + source));
                var sb = new StringBuilder(32);
                for (int i = 0; i < 16; i++) sb.Append(hash[i].ToString("X2"));
                _cache = sb.ToString();
            }
            return _cache;
        }

        /// <summary>展示用短格式：XXXX-XXXX-XXXX-XXXX（给老板在后台核对/登记设备用）</summary>
        public static string GetDisplay()
        {
            string raw = Get();
            return raw.Substring(0, 4) + "-" + raw.Substring(4, 4) + "-" +
                   raw.Substring(8, 4) + "-" + raw.Substring(12, 4);
        }

        private static string ReadMachineGuid()
        {
            try
            {
                return Registry.GetValue(
                    @"HKEY_LOCAL_MACHINE\SOFTWARE\Microsoft\Cryptography",
                    "MachineGuid", null) as string;
            }
            catch
            {
                return null;
            }
        }
    }
}
