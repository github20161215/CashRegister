using System;
using System.Collections.Generic;
using System.Linq;
using System.Text;
using System.Threading.Tasks;
using System.Windows.Forms;

namespace CashRegister
{
    internal static class Program
    {
        [STAThread]
        static void Main()
        {
            Application.EnableVisualStyles();
            Application.SetCompatibleTextRenderingDefault(false);
            try
            {
                Application.Run(new Form1()); // 换成你的窗体
            }
            catch (Exception ex)
            {
                MessageBox.Show(L.T("CrashBody", ex.Message, ex.StackTrace),
                                L.T("CrashTitle"), MessageBoxButtons.OK, MessageBoxIcon.Error);
            }
        }
    }
}
